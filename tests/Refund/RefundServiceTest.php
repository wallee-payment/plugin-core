<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Refund;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\Exception\RefundException;
use Wallee\PluginCore\Refund\LineItem\LineItemReduction;
use Wallee\PluginCore\Refund\LineItem\LineItemReductionCollection;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\RefundCollection;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\RefundGatewayInterface;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Refund\State as StateEnum;
use Wallee\PluginCore\Refund\Type as TypeEnum;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\Invoice\Invoice;
use Wallee\PluginCore\Transaction\Invoice\InvoiceCollection;
use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionService;

class RefundServiceTest extends TestCase
{
    /** @var Refund[] The refunds the gateway reports for the transaction. */
    private array $existingRefunds = [];
    private MockObject|RefundGatewayInterface $gateway;
    /** @var InvoiceSearchCriteria[] */
    private array $invoiceSearches = [];
    /** @var Invoice[] The invoices the invoice search finds. */
    private array $invoices = [];
    private MockObject|InvoiceService $invoiceService;
    private MockObject|TransactionService $transactionService;
    private MockObject|LoggerInterface $logger;
    private RefundService $service;

    protected function setUp(): void
    {
        $this->gateway = $this->createMock(RefundGatewayInterface::class);
        $this->transactionService = $this->createMock(TransactionService::class);
        $this->invoiceService = $this->createMock(InvoiceService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        // Tests set $existingRefunds and $invoices to shape what is left on the transaction.
        $this->gateway->method('findByTransaction')->willReturnCallback(
            fn (): RefundCollection => new RefundCollection(...$this->existingRefunds),
        );
        $this->invoiceService->method('search')->willReturnCallback(
            function (int $spaceId, InvoiceSearchCriteria $criteria): InvoiceCollection {
                $this->invoiceSearches[] = $criteria;

                return new InvoiceCollection(...$this->invoices);
            },
        );

        $this->service = new RefundService(
            $this->gateway,
            $this->transactionService,
            $this->invoiceService,
            $this->logger,
        );
    }

    public function testValidateRefundAmountExceedsTotal(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 100.00;
        $transaction->refundedAmount = 0.00;
        $transaction->lineItems = [$this->lineItem('item-a', 1, 100.00)];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 150.00, // Exceeds 100
            merchantReference: 'ref-1',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        );

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund amount 150 exceeds the remaining amount 100 for transaction 123.");

        $this->service->createRefund($spaceId, $context);
    }

    public function testValidateRefundLineItemExceedsOriginal(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $itemA = new LineItem();
        $itemA->uniqueId = 'item-a';
        $itemA->quantity = 1;
        $itemA->amountIncludingTax = 50.00;
        $itemA->unitPriceIncludingTax = 50.00;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 100.00;
        $transaction->lineItems = [$itemA, $this->lineItem('item-b', 1, 50.00)];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 60.00,
            merchantReference: 'ref-1',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('item-a', 1), // Worth 50.00
            ),
        );

        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Consistency Error: Total provided refund amount (60.00) does not match the sum of line item reductions (50.00) for transaction 123.");

        // The reductions sum to 50.00 but the total claims 60.00, and the fallback is not allowed.
        $this->service->createRefund($spaceId, $context);
    }

    public function testSuccessfulFullRefund(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 100.00;
        $transaction->lineItems = [$this->lineItem('item-a', 1, 100.00)];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 100.00,
            merchantReference: 'ref-full',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        );

        $expectedRefund = new Refund();
        $expectedRefund->id = 777;
        $expectedRefund->externalId = "earlier-refund-777";
        $expectedRefund->state = StateEnum::SUCCESSFUL;

        $this->gateway->expects($this->once())
            ->method('refund')
            ->with($spaceId, $context)
            ->willReturn($expectedRefund);

        $result = $this->service->createRefund($spaceId, $context);

        $this->assertSame($expectedRefund, $result);
        $this->assertEquals(StateEnum::SUCCESSFUL, $result->state);
    }

    public function testSuccessfulPartialRefund(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 100.00;
        $transaction->lineItems = [$this->lineItem('item-a', 1, 100.00)];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 20.00,
            merchantReference: 'ref-partial',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        );

        $expectedRefund = new Refund();
        $expectedRefund->id = 778;
        $expectedRefund->externalId = "earlier-refund-778";
        $expectedRefund->amount = 20.00;
        $expectedRefund->state = StateEnum::SUCCESSFUL;

        $this->gateway->expects($this->once())
            ->method('refund')
            ->with($spaceId, $context)
            ->willReturn($expectedRefund);

        $result = $this->service->createRefund($spaceId, $context);

        $this->assertEquals(20.00, $result->amount);
    }

    public function testGatewayFailure(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 100.00;
        $transaction->lineItems = [$this->lineItem('item-a', 1, 100.00)];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 50.00,
            merchantReference: 'ref-fail',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        );

        $this->gateway->expects($this->once())
            ->method('refund')
            ->willThrowException(new \Exception("SDK Error"));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("SDK Error");

        $this->service->createRefund($spaceId, $context);
    }
    public function testValidateRefundItemTotalExceedsOriginal(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $itemA = new LineItem();
        $itemA->uniqueId = 'item-a';
        $itemA->quantity = 2;
        $itemA->amountIncludingTax = 0.03;
        $itemA->unitPriceIncludingTax = 0.015;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 100.00;
        $transaction->lineItems = [$itemA, $this->lineItem('item-b', 1, 50.00)];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 0.04,
            merchantReference: 'ref-1',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('item-a', 1, 0.04),
            ),
        );

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund amount 0.04 for item 'item-a' exceeds remaining item amount 0.03 in transaction 123.");

        $this->service->createRefund($spaceId, $context);
    }
    public function testListRefunds(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $refundA = new Refund();
        $refundA->id = 1;
        $refundA->externalId = "earlier-refund-1";
        $refundA->amount = 10.00;

        $refundB = new Refund();
        $refundB->id = 2;
        $refundB->externalId = "earlier-refund-2";
        $refundB->amount = 20.00;

        $this->existingRefunds = [$refundA, $refundB];

        $result = $this->service->getRefunds($spaceId, $transactionId, );

        $this->assertCount(2, $result, );
        $this->assertSame($refundA, $result->all()[0], );
        $this->assertSame($refundB, $result->all()[1], );
    }

    public function testGetRefundableLineItemsFallsBackToTheTransactionWithoutRefundOrInvoice(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $product = new LineItem();
        $product->uniqueId = 'product-1';
        $product->amountIncludingTax = 100.00;

        // Discount and zero-amount lines are returned too: a full refund needs them.
        $discount = new LineItem();
        $discount->uniqueId = 'discount-1';
        $discount->type = LineItem::TYPE_DISCOUNT;
        $discount->amountIncludingTax = -20.00;

        $freeGift = new LineItem();
        $freeGift->uniqueId = 'gift-1';
        $freeGift->amountIncludingTax = 0.00;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->lineItems = [$product, $discount, $freeGift];

        // No refund and no invoice exist, so the transaction's line items are refundable.
        $this->transactionService->expects($this->once())
            ->method('getTransaction')
            ->with($spaceId, $transactionId)
            ->willReturn($transaction);

        $result = $this->service->getRefundableLineItems($spaceId, $transactionId);

        $this->assertSame([$product, $discount, $freeGift], $result->all());
        $this->assertCount(1, $this->invoiceSearches);
    }

    public function testGetRefundableLineItemsSkipsANewerFailedRefund(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $older = new Refund();
        $older->id = 1;
        $older->externalId = "earlier-refund-1";
        $older->state = StateEnum::SUCCESSFUL;
        $older->createdOn = new \DateTimeImmutable('2026-01-01T10:00:00Z');
        $older->reducedLineItems = new LineItemCollection();

        $remainingItem = new LineItem();
        $remainingItem->uniqueId = 'product-1';
        $remainingItem->amountIncludingTax = 50.00;

        // A discount in the reduced state is returned with the product.
        $remainingDiscount = new LineItem();
        $remainingDiscount->uniqueId = 'discount-1';
        $remainingDiscount->type = LineItem::TYPE_DISCOUNT;
        $remainingDiscount->amountIncludingTax = -10.00;

        $latest = new Refund();
        $latest->id = 2;
        $latest->externalId = "earlier-refund-2";
        $latest->state = StateEnum::SUCCESSFUL;
        $latest->createdOn = new \DateTimeImmutable('2026-01-02T10:00:00Z');
        $latest->reducedLineItems = new LineItemCollection($remainingItem, $remainingDiscount);

        // A newer but FAILED refund must not win.
        $failed = new Refund();
        $failed->id = 3;
        $failed->externalId = "earlier-refund-3";
        $failed->state = StateEnum::FAILED;
        $failed->createdOn = new \DateTimeImmutable('2026-01-03T10:00:00Z');

        $this->existingRefunds = [$older, $latest, $failed];

        // The invoice is not read when a refund exists.
        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(1, 100.00, 'EUR'));

        $result = $this->service->getRefundableLineItems($spaceId, $transactionId);

        $this->assertSame([$remainingItem, $remainingDiscount], $result->all());
        $this->assertSame([], $this->invoiceSearches);
    }

    public function testGetRefundableLineItemsThrowsWhenLatestSuccessfulRefundReportsNoReducedState(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $refund = new Refund();
        $refund->id = 7;
        $refund->externalId = "earlier-refund-7";
        $refund->state = StateEnum::SUCCESSFUL;
        $refund->reducedLineItems = null;

        $this->existingRefunds = [$refund];

        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(3, 10.00 / 3, 'EUR'));

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('Refund 7 of transaction 123 in space 1 reports no reduced line items.');

        $this->service->getRefundableLineItems($spaceId, $transactionId);
    }

    public function testGetRefundableLineItemsReturnsEmptyWhenNothingIsLeftToRefund(): void
    {
        $refund = new Refund();
        $refund->id = 8;
        $refund->externalId = "earlier-refund-8";
        $refund->state = StateEnum::SUCCESSFUL;
        $refund->reducedLineItems = new LineItemCollection();

        $this->existingRefunds = [$refund];

        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(1, 10.00, 'EUR'));

        $this->assertCount(0, $this->service->getRefundableLineItems(1, 123));
    }

    public function testDiscountLineRejectsAPositiveAmount(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $discountItem = new LineItem();
        $discountItem->uniqueId = 'discount-1';
        $discountItem->type = LineItem::TYPE_DISCOUNT;
        $discountItem->amountIncludingTax = -10.00;
        $discountItem->quantity = 1;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 50.00;
        $transaction->lineItems = [$this->lineItem('product-1', 1, 60.00), $discountItem];

        $this->transactionService->method('getTransaction')->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 10.00,
            merchantReference: 'ref-fail',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('discount-1', 1, 10.00),
            ),
        );

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund amount 10.00 for item 'discount-1' must have the same sign as the remaining item amount -10.00 in transaction 123.");

        $this->service->createRefund($spaceId, $context);
    }

    public function testRefundOfZeroIsRejected(): void
    {
        $spaceId = 1;
        $transactionId = 123;

        $freeItem = new LineItem();
        $freeItem->uniqueId = 'free-1';
        $freeItem->type = LineItem::TYPE_PRODUCT;
        $freeItem->amountIncludingTax = 0.00;
        $freeItem->quantity = 1;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 50.00;
        $transaction->lineItems = [$freeItem];

        $this->transactionService->method('getTransaction')->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: 0.00,
            merchantReference: 'ref-fail',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('free-1', 1),
            ),
        );

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund amount 0.00 for transaction 123 must be greater than zero.");

        $this->service->createRefund($spaceId, $context);
    }

    public function testReturnedUnitsAreValuedAsTheirShareOfTheLineTotal(): void
    {
        // 3 units for 10.00: returning 2 is worth 6.67, as the API values it, not 2 x 3.33.
        $item = new LineItem();
        $item->uniqueId = 'item-a';
        $item->quantity = 3;
        $item->amountIncludingTax = 10.00;
        $item->unitPriceIncludingTax = 3.33;
        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = 123;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 10.00;
        $transaction->lineItems = [$item];
        $this->transactionService->method('getTransaction')->willReturn($transaction);

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->anything(), $this->mugsReturned(2))
            ->willReturn(new Refund());

        $this->service->createRefund(1, new RefundContext(
            transactionId: 123,
            amount: 6.67,
            merchantReference: 'ref-share',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(new RefundLineItem('item-a', 2)),
        ));
    }

    public function testFindByIdDelegatesToGatewayAndReturnsRefund(): void
    {
        $refund = new Refund();
        $refund->id = 555;
        $refund->externalId = "earlier-refund-555";
        $refund->transactionId = 123;

        $this->gateway->expects($this->once())
            ->method('findById')
            ->with(1, 555)
            ->willReturn($refund);

        $this->assertSame($refund, $this->service->findById(1, 555));
    }

    public function testFindByIdPropagatesGatewayException(): void
    {
        $this->gateway->method('findById')
            ->willThrowException(new RefundException('boom'));

        $this->expectException(RefundException::class);

        $this->service->findById(1, 555);
    }

    #[DataProvider('remainingAmountWithFloatNoiseProvider')]
    public function testRefundOfExactRemainingAmountIsNotRejectedByFloatPrecision(
        float $productAmount,
        float $discountAmount,
        float $refundAmount,
    ): void {
        $spaceId = 1;
        $transactionId = 123;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = $productAmount;
        $transaction->lineItems = [
            $this->lineItem('product-1', 1, $productAmount),
            $this->lineItem('discount-1', 1, $discountAmount, LineItem::TYPE_DISCOUNT),
        ];

        $this->transactionService->method('getTransaction')
            ->willReturn($transaction);

        $context = new RefundContext(
            transactionId: $transactionId,
            amount: $refundAmount,
            merchantReference: 'ref-remaining',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        );

        $expectedRefund = new Refund();
        $expectedRefund->amount = $refundAmount;

        $this->gateway->expects($this->once())
            ->method('refund')
            ->willReturn($expectedRefund);

        $result = $this->service->createRefund($spaceId, $context);

        $this->assertEquals($refundAmount, $result->amount);
    }

    /**
     * @return array<string, array{float, float, float}>
     */
    public static function remainingAmountWithFloatNoiseProvider(): array
    {
        // product line amount, discount line amount, refund amount
        return [
            '115.57 - 28.43' => [115.57, -28.43, 87.14],
            '110.53 - 34.49' => [110.53, -34.49, 76.04],
        ];
    }

    private function kuwaitiDinarTransaction(int $transactionId, float $itemAmount): Transaction
    {
        $item = new LineItem();
        $item->uniqueId = 'item-a';
        $item->quantity = 1;
        $item->amountIncludingTax = $itemAmount;
        $item->unitPriceIncludingTax = $itemAmount;

        // A second line keeps the remaining total above the first line's amount.
        $other = new LineItem();
        $other->uniqueId = 'item-b';
        $other->quantity = 1;
        $other->amountIncludingTax = 100.000 - $itemAmount;
        $other->unitPriceIncludingTax = 100.000 - $itemAmount;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('KWD');
        $transaction->authorizedAmount = 100.000;
        $transaction->refundedAmount = 0.0;
        $transaction->lineItems = [$item, $other];

        return $transaction;
    }

    public function testRefundOfExactRemainingAmountIsAcceptedForThreeDecimalCurrency(): void
    {
        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = 123;
        $transaction->currency = new CurrencyCode('KWD');
        $transaction->authorizedAmount = 115.570;
        $transaction->lineItems = [
            $this->lineItem('product-1', 1, 115.570),
            $this->lineItem('discount-1', 1, -28.430, LineItem::TYPE_DISCOUNT),
        ];

        $this->transactionService->method('getTransaction')->willReturn($transaction);
        $this->gateway->expects($this->once())->method('refund')->willReturn(new Refund());

        $this->service->createRefund(1, new RefundContext(
            transactionId: 123,
            amount: 87.140,
            merchantReference: 'ref-kwd-remaining',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        ));
    }

    public function testLineAmountAboveWhatIsLeftByOneSubunitIsRejectedForThreeDecimalCurrency(): void
    {
        $this->transactionService->method('getTransaction')
            ->willReturn($this->kuwaitiDinarTransaction(123, 10.000));
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund amount 10.005 for item 'item-a' exceeds remaining item amount 10.000 in transaction 123.");

        // 10.005 KWD against a 10.000 KWD item: 5 fils too much.
        $this->service->createRefund(1, new RefundContext(
            transactionId: 123,
            amount: 10.005,
            merchantReference: 'ref-kwd-item',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('item-a', amount: 10.005),
            ),
        ));
    }

    public function testLineItemSumDifferingFromTotalByOneSubunitIsRejectedForThreeDecimalCurrency(): void
    {
        $this->transactionService->method('getTransaction')
            ->willReturn($this->kuwaitiDinarTransaction(123, 10.000));
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('Total provided refund amount (5.005) does not match the sum of line item reductions (5.000)');

        // Items reduce 5.000 KWD but the total claims 5.005 KWD: 5 fils apart.
        $this->service->createRefund(1, new RefundContext(
            transactionId: 123,
            amount: 5.005,
            merchantReference: 'ref-kwd-total',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('item-a', amount: 5.000),
            ),
        ));
    }

    public function testLineItemsAreKeptWhenReductionsMatchAmount(): void
    {
        $this->transactionService->method('getTransaction')
            ->willReturn($this->threeUnitTransaction(123));

        // Exactly the requested amount.
        $context = new RefundContext(
            transactionId: 123,
            amount: 0.99,
            merchantReference: 'ref-exact',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(
                new RefundLineItem('item-a', amount: 0.99),
            ),
        );

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    private function transactionWithItem(int $quantity, float $unitPrice, string $currency): Transaction
    {
        $item = new LineItem();
        $item->uniqueId = 'item-a';
        $item->quantity = $quantity;
        $item->amountIncludingTax = $quantity * $unitPrice;
        $item->unitPriceIncludingTax = $unitPrice;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = 123;
        $transaction->currency = new CurrencyCode($currency);
        $transaction->authorizedAmount = $quantity * $unitPrice;
        $transaction->lineItems = [$item];

        return $transaction;
    }

    public function testFallbackDoesNotBypassTheRemainingAmountCheck(): void
    {
        $this->transactionService->method('getTransaction')
            ->willReturn($this->threeUnitTransaction(123));
        $this->gateway->expects($this->never())->method('refund');
        $this->logger->expects($this->never())->method('warning');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('Refund amount 3.01 exceeds the remaining amount 3 for transaction 123.');

        // Mismatching reductions AND an amount above the 3.00 balance: still rejected.
        $this->service->createRefund(1, $this->refundAllowingFallback(3.01, new RefundLineItem('item-a', amount: 0.99)));
    }

    private function threeUnitTransaction(int $transactionId): Transaction
    {
        $item = new LineItem();
        $item->uniqueId = 'item-a';
        $item->quantity = 3;
        $item->amountIncludingTax = 3.00;
        $item->unitPriceIncludingTax = 1.00;

        $transaction = new Transaction();
        $transaction->state = TransactionState::FULFILL;
        $transaction->id = $transactionId;
        $transaction->currency = new CurrencyCode('EUR');
        $transaction->authorizedAmount = 3.00;
        $transaction->lineItems = [$item];

        return $transaction;
    }

    /**
     * @return array<string, array{float, bool}>
     */
    public static function remainingAfterARefundProvider(): array
    {
        return [
            'the base total is accepted' => [6.67, true],
            'one cent above the base total is rejected' => [6.68, false],
        ];
    }

    public function testBaseIsTheLatestRefundThatHasNotFailedEvenWhenPending(): void
    {
        $successful = $this->refundLeaving(1, StateEnum::SUCCESSFUL, '2026-01-01T10:00:00Z', $this->lineItem('item-a', 3, 10.00));
        $pendingLine = $this->lineItem('item-a', 2, 6.67);
        $pending = $this->refundLeaving(2, StateEnum::PENDING, '2026-01-02T10:00:00Z', $pendingLine);
        $this->existingRefunds = [$pending, $successful];

        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(3, 10.00 / 3, 'EUR'));

        $result = $this->service->getRefundableLineItems(1, 123);

        $this->assertCount(1, $result);
        $this->assertSame($pendingLine, $result->first());
        $this->assertSame([], $this->invoiceSearches);
    }

    public function testANewerFailedRefundIsSkippedWhenRefunding(): void
    {
        // The FAILED refund claims nothing is left; the SUCCESSFUL one leaves 6.67.
        $this->existingRefunds = [
            $this->refundLeaving(1, StateEnum::SUCCESSFUL, '2026-01-01T10:00:00Z', $this->lineItem('item-a', 2, 6.67)),
            $this->refundLeaving(2, StateEnum::FAILED, '2026-01-02T10:00:00Z'),
        ];
        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(3, 10.00 / 3, 'EUR'));
        $this->gateway->expects($this->once())->method('refund')->willReturn(new Refund());

        $this->service->createRefund(1, $this->amountOnly(6.67));
    }

    public function testBaseIsTheInvoiceWhenNoRefundExists(): void
    {
        // Partial capture: 1 of 2 units of 50.00 was invoiced.
        $invoiceLine = $this->lineItem('item-a', 1, 50.00);
        $this->invoices = [$this->invoiceWith($invoiceLine)];

        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(2, 50.00, 'EUR'));

        $result = $this->service->getRefundableLineItems(1, 123);

        $this->assertCount(1, $result);
        $this->assertSame($invoiceLine, $result->first());

        // The newest invoice of the transaction that is not canceled.
        $this->assertCount(1, $this->invoiceSearches);
        $criteria = $this->invoiceSearches[0];
        $this->assertSame(1, $criteria->limit);
        $this->assertSame('id', $criteria->sortField);
        $this->assertSame('DESC', $criteria->sortOrder);
        $this->assertSame(123, $criteria->filters['completion.lineItemVersion.transaction.id']);
        $operatorFilters = array_values(array_filter($criteria->filters, static fn ($filter): bool => $filter instanceof SearchFilter));
        $this->assertEquals([new SearchFilter('state', SearchOperator::NOT_EQUALS, 'CANCELED')], $operatorFilters);
    }

    public function testPartialCaptureRejectsReturningMoreUnitsThanInvoiced(): void
    {
        $this->givenPartiallyCapturedTransaction();
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund quantity 2 for item 'item-a' exceeds remaining quantity 1 in transaction 123.");

        $this->service->createRefund(1, new RefundContext(
            transactionId: 123,
            amount: 50.00,
            merchantReference: 'ref-two-units',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(new RefundLineItem('item-a', 2)),
        ));
    }

    public function testPartialCaptureRejectsAnAmountAboveTheInvoice(): void
    {
        $this->givenPartiallyCapturedTransaction();
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('Refund amount 60 exceeds the remaining amount 50 for transaction 123.');

        $this->service->createRefund(1, $this->amountOnly(60.00));
    }

    /**
     * @return array<string, array{TransactionState}>
     */
    public static function uncapturedStateProvider(): array
    {
        return ['authorized' => [TransactionState::AUTHORIZED], 'voided' => [TransactionState::VOIDED]];
    }

    #[DataProvider('uncapturedStateProvider')]
    public function testNothingIsRefundableBeforeTheCapture(TransactionState $state): void
    {
        $transaction = $this->transactionWithItem(1, 10.00, 'EUR');
        $transaction->state = $state;
        $this->transactionService->method('getTransaction')->willReturn($transaction);
        $this->gateway->expects($this->never())->method('refund');

        $this->assertSame(0.0, $this->service->getRefundableAmount(1, 123));
        $this->assertTrue($this->service->getRefundableLineItems(1, 123)->isEmpty());

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Transaction 123 is {$state->value}: only a captured transaction can be refunded.");
        $this->service->createRefund(1, $this->amountOnly(10.00));
    }

    public function testRefundableAmountAfterAPartialCapture(): void
    {
        $this->givenPartiallyCapturedTransaction();

        $this->assertSame(50.00, $this->service->getRefundableAmount(1, 123));
    }

    public function testRefundableAmountCountsDiscountsAndEarlierRefunds(): void
    {
        $this->givenProductWithDiscount();
        $this->assertSame(90.00, $this->service->getRefundableAmount(1, 123));

        $this->existingRefunds = [
            $this->refundLeaving(
                1,
                StateEnum::PENDING,
                '2026-01-01T10:00:00Z',
                $this->lineItem('product-1', 1, 60.00),
                $this->lineItem('discount-1', 1, -10.00, LineItem::TYPE_DISCOUNT),
            ),
        ];
        $this->assertSame(50.00, $this->service->getRefundableAmount(1, 123));
    }

    private function mugsReturned(float $quantity): LineItemReductionCollection
    {
        return new LineItemReductionCollection(new LineItemReduction('item-a', $quantity, 0.0));
    }

    /**
     * @return array<string, array{RefundLineItem, string}>
     */
    public static function rejectedLineItemProvider(): array
    {
        return [
            'more than was paid after the discount' => [new RefundLineItem('product-1', 1, 100.00), 'negative total of -10.00'],
            'the discount alone' => [new RefundLineItem('discount-1', 1), 'add up to -10.00'],
        ];
    }

    public function testThePreviewIsWhatTheRefundSends(): void
    {
        $this->givenThreeMugsForTen();
        $lineItem = new RefundLineItem('item-a', 1, 5.00);
        // One mug is worth 3.33; the other 1.67 comes off the two mugs kept.
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->anything(), new LineItemReductionCollection(new LineItemReduction('item-a', 1.0, 0.835)))
            ->willReturn(new Refund());

        $this->assertSame(5.00, $this->service->calculateRefundAmount(1, 123, new RefundLineItemCollection($lineItem)));
        $this->service->createRefund(1, $this->refundOf(null, $lineItem));
    }

    #[DataProvider('rejectedLineItemProvider')]
    public function testThePreviewRejectsWhatCreateRefundRejects(RefundLineItem $lineItem, string $message): void
    {
        $this->givenProductWithDiscount();

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage($message);

        $this->service->calculateRefundAmount(1, 123, new RefundLineItemCollection($lineItem));
    }

    public function testPartialCaptureAcceptsTheInvoicedAmount(): void
    {
        $this->givenPartiallyCapturedTransaction();
        $context = $this->amountOnly(50.00);
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    public function testBaseIsTheTransactionWithoutRefundOrInvoice(): void
    {
        $transaction = $this->transactionWithItem(2, 50.00, 'EUR');
        $this->transactionService->expects($this->once())->method('getTransaction')->willReturn($transaction);
        $this->gateway->expects($this->once())->method('refund')->willReturn(new Refund());

        $this->service->createRefund(1, $this->amountOnly(100.00));

        $this->assertCount(1, $this->invoiceSearches);
    }

    public function testQuantityReductionIsValuedAgainstTheBaseLine(): void
    {
        // The original line is 3 x 10.00; after a refund 2 units for 6.67 are left.
        // Returning 1 is worth 3.34 against what is left (3.33 against the original line).
        $this->existingRefunds = [
            $this->refundLeaving(1, StateEnum::SUCCESSFUL, '2026-01-01T10:00:00Z', $this->lineItem('item-a', 2, 6.67)),
        ];
        $item = $this->lineItem('item-a', 3, 10.00);
        $transaction = $this->transactionWithItem(3, 10.00 / 3, 'EUR');
        $transaction->lineItems = [$item];
        $this->transactionService->method('getTransaction')->willReturn($transaction);

        $context = new RefundContext(
            transactionId: 123,
            amount: 3.34,
            merchantReference: 'ref-one-of-two',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(new RefundLineItem('item-a', 1)),
        );

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    #[DataProvider('remainingAfterARefundProvider')]
    public function testRemainingAmountIsTheBaseTotal(float $amount, bool $accepted): void
    {
        // The transaction does not count the refund yet (authorized 10.00, refunded 0.00),
        // but its reduced line items leave 6.67.
        $this->existingRefunds = [
            $this->refundLeaving(1, StateEnum::PENDING, '2026-01-01T10:00:00Z', $this->lineItem('item-a', 2, 6.67)),
        ];
        $transaction = $this->transactionWithItem(3, 10.00 / 3, 'EUR');
        $transaction->refundedAmount = 0.0;
        $this->transactionService->method('getTransaction')->willReturn($transaction);

        if (!$accepted) {
            $this->gateway->expects($this->never())->method('refund');
            $this->expectException(InvalidRefundException::class);
            $this->expectExceptionMessage('Refund amount 6.68 exceeds the remaining amount 6.67 for transaction 123.');
        } else {
            $this->gateway->expects($this->once())->method('refund')->willReturn(new Refund());
        }

        $this->service->createRefund(1, $this->amountOnly($amount));
    }

    private function amountOnly(float $amount): RefundContext
    {
        return new RefundContext(
            transactionId: 123,
            amount: $amount,
            merchantReference: 'ref-amount',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        );
    }

    /**
     * A cart of 2 x 50.00 of which 1 unit was captured and invoiced.
     */
    private function givenPartiallyCapturedTransaction(): void
    {
        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(2, 50.00, 'EUR'));
        $this->invoices = [$this->invoiceWith($this->lineItem('item-a', 1, 50.00))];
    }

    private function invoiceWith(LineItem ...$lineItems): Invoice
    {
        $invoice = new Invoice();
        $invoice->id = 900;
        $invoice->state = InvoiceState::OPEN;
        $invoice->lineItems = new LineItemCollection(...$lineItems);

        return $invoice;
    }

    private function lineItem(string $uniqueId, float $quantity, float $amount, string $type = LineItem::TYPE_PRODUCT): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = $uniqueId;
        $item->type = $type;
        $item->quantity = $quantity;
        $item->amountIncludingTax = $amount;
        $item->unitPriceIncludingTax = $quantity != 0.0 ? round($amount / $quantity, 2) : $amount;

        return $item;
    }

    private function refundLeaving(int $id, StateEnum $state, string $createdOn, LineItem ...$reducedLineItems): Refund
    {
        $refund = new Refund();
        $refund->id = $id;
        $refund->externalId = "earlier-refund-$id";
        $refund->state = $state;
        $refund->createdOn = new \DateTimeImmutable($createdOn);
        $refund->reducedLineItems = $state === StateEnum::FAILED ? null : new LineItemCollection(...$reducedLineItems);

        return $refund;
    }

    public function testProductAndDiscountRefundedTogetherAreSent(): void
    {
        $this->givenProductWithDiscount();
        $context = $this->refundOf(90.00, new RefundLineItem('product-1', 1), new RefundLineItem('discount-1', 1));

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    public function testAReturnedProductTakesItsDiscountWithIt(): void
    {
        $this->givenProductWithDiscount();
        $lineItems = new RefundLineItemCollection(new RefundLineItem('product-1', 1));
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->anything(), new LineItemReductionCollection(
                new LineItemReduction('product-1', 1.0, 0.0),
                new LineItemReduction('discount-1', 1.0, 0.0),
            ))
            ->willReturn(new Refund());

        $this->assertSame(90.00, $this->service->calculateRefundAmount(1, 123, $lineItems));
        $this->service->createRefund(1, $this->refundOf(null, ...$lineItems->all()));
    }

    public function testProductRefundedForMoreThanWasPaidIsRejected(): void
    {
        $this->givenProductWithDiscount();
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('The refund would leave a negative total of -10.00 on transaction 123: it gives back more than was paid after discounts.');

        $this->service->createRefund(1, $this->refundOf(100.00, new RefundLineItem('product-1', 1, 100.00)));
    }

    public function testDiscountRefundedAloneIsRejected(): void
    {
        $this->givenProductWithDiscount();
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('The line item reductions add up to -10.00 for transaction 123; a refund must be greater than zero.');

        $this->service->createRefund(1, $this->refundOf(10.00, new RefundLineItem('discount-1', 1)));
    }

    public function testNegativeReturnedQuantityIsRejected(): void
    {
        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(3, 1.00, 'EUR'));
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund quantity -1 for item 'item-a' in transaction 123 cannot be negative.");

        $this->service->createRefund(1, $this->refundOf(1.00, new RefundLineItem('item-a', -1, 0.5)));
    }

    public function testLineWithNothingLeftAcceptsNoAmount(): void
    {
        $transaction = $this->transactionWithItem(1, 10.00, 'EUR');
        $transaction->lineItems = [$this->lineItem('item-a', 1, 10.00), $this->lineItem('item-b', 0, 0.0)];
        $this->transactionService->method('getTransaction')->willReturn($transaction);
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund amount 0.01 for item 'item-b' exceeds remaining item amount 0.00 in transaction 123.");

        $this->service->createRefund(1, $this->refundOf(
            10.00,
            new RefundLineItem('item-a', 1),
            new RefundLineItem('item-b', amount: 0.01),
        ));
    }

    /**
     * A product of 100.00 with a discount line of -10.00 on the order.
     */
    private function givenProductWithDiscount(): void
    {
        $transaction = $this->transactionWithItem(1, 90.00, 'EUR');
        $transaction->lineItems = [
            $this->lineItem('product-1', 1, 100.00),
            $this->lineItem('discount-1', 1, -10.00, LineItem::TYPE_DISCOUNT),
        ];
        $this->transactionService->method('getTransaction')->willReturn($transaction);
    }

    private function refundOf(?float $amount, RefundLineItem ...$lineItems): RefundContext
    {
        return new RefundContext(
            transactionId: 123,
            amount: $amount,
            merchantReference: 'ref-lines',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(...$lineItems),
        );
    }

    public function testLineItemsWithoutAnAmountAreSentWithoutOne(): void
    {
        // 2 of 3 units of a 10.00 line: the API computes 6.67 itself.
        $transaction = $this->transactionWithItem(3, 10.00 / 3, 'EUR');
        $transaction->lineItems = [$this->lineItem('item-a', 3, 10.00)];
        $this->transactionService->method('getTransaction')->willReturn($transaction);
        $context = $this->refundOf(null, new RefundLineItem('item-a', 2));

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context), $this->mugsReturned(2))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    public function testLineItemsWithoutAnAmountAreCheckedAgainstTheirSum(): void
    {
        // The line asks for 6.67, but a -5.00 discount leaves only 5.00 to refund.
        $transaction = $this->transactionWithItem(3, 10.00 / 3, 'EUR');
        $transaction->lineItems = [
            $this->lineItem('item-a', 3, 10.00),
            $this->lineItem('discount-1', 1, -5.00, LineItem::TYPE_DISCOUNT),
        ];
        $this->transactionService->method('getTransaction')->willReturn($transaction);
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('The refund would leave a negative total of -1.67 on transaction 123: it gives back more than was paid after discounts.');

        $this->service->createRefund(1, $this->refundOf(null, new RefundLineItem('item-a', 2, 6.67)));
    }

    public function testDiscountAloneWithoutAnAmountIsRejected(): void
    {
        $this->givenProductWithDiscount();
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('The line item reductions add up to -10.00 for transaction 123; a refund must be greater than zero.');

        $this->service->createRefund(1, $this->refundOf(null, new RefundLineItem('discount-1', 1)));
    }

    public function testRefundWithoutLineItemsOrAmountIsRejected(): void
    {
        $this->transactionService->method('getTransaction')->willReturn($this->transactionWithItem(1, 10.00, 'EUR'));
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('Refund for transaction 123 has neither line items nor an amount: an amount-only refund needs an amount.');

        $this->service->createRefund(1, $this->refundOf(null));
    }
    /**
     * A line of 3 mugs for 10.00.
     */
    private function givenThreeMugsForTen(): void
    {
        $transaction = $this->transactionWithItem(3, 10.00 / 3, 'EUR');
        $transaction->lineItems = [$this->lineItem('item-a', 3, 10.00)];
        $this->transactionService->method('getTransaction')->willReturn($transaction);
    }

    private function refundAllowingFallback(?float $amount, RefundLineItem ...$lineItems): RefundContext
    {
        return new RefundContext(
            transactionId: 123,
            amount: $amount,
            merchantReference: 'ref-fallback',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
            lineItems: new RefundLineItemCollection(...$lineItems),
            allowAmountOnlyFallback: true,
        );
    }

    /**
     * @return array<string, array{string, int, float, float, float|null, float}>
     */
    public static function amountMismatchProvider(): array
    {
        // currency, quantity, unit price, returned quantity, line amount, refund amount
        return [
            'one cent over the line items' => ['EUR', 3, 1.00, 0, 0.99, 1.00],
            'one cent under the line items' => ['EUR', 3, 1.00, 0, 1.02, 1.01],
            'two units of a 3 for 10.00 line plus 2.00 of shipping' => ['EUR', 3, 10.00 / 3, 2, null, 8.67],
            'three-decimal currency, one fils over' => ['KWD', 3, 1.000, 0, 0.999, 1.000],
            'zero-decimal currency, one yen over' => ['JPY', 3, 100.0, 0, 99.0, 100.0],
        ];
    }

    /**
     * A gap of any size between the amount and the line items is rejected unless the caller
     * allows the amount-only fallback.
     */
    #[DataProvider('amountMismatchProvider')]
    public function testMismatchingAmountIsRejectedWithoutTheFallback(
        string $currency,
        int $quantity,
        float $unitPrice,
        float $returnedQuantity,
        ?float $lineAmount,
        float $amount,
    ): void {
        $this->transactionService->method('getTransaction')
            ->willReturn($this->transactionWithItem($quantity, $unitPrice, $currency));
        $this->gateway->expects($this->never())->method('refund');
        $this->logger->expects($this->never())->method('warning');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('Leave the amount out to refund the line items, or allow the amount-only fallback');

        $this->service->createRefund(1, $this->refundOf($amount, new RefundLineItem('item-a', $returnedQuantity, $lineAmount)));
    }

    public function testMismatchingAmountIsRefundedAmountOnlyWhenTheFallbackIsAllowed(): void
    {
        // A credit note returns 2 of 3 mugs (a line of 3 for 10.00: the mugs are worth 6.67)
        // and also gives back 2.00 of shipping, which is not a line item: 8.67 in all.
        $this->givenThreeMugsForTen();
        $context = new RefundContext(
            transactionId: 123,
            amount: 8.67,
            merchantReference: 'credit-note-1',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'external-1',
            lineItems: new RefundLineItemCollection(new RefundLineItem('item-a', 2)),
            allowAmountOnlyFallback: true,
        );

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('refunding the amount without line items'),
                $this->callback(static fn (array $logContext): bool => $logContext['transactionId'] === 123
                    && $logContext['amount'] === 8.67
                    && $logContext['lineItemTotal'] === 6.67
                    && $logContext['gap'] === 2.00),
            );

        $expectedRefund = new Refund();
        $expectedRefund->externalId = "earlier-refund-888";
        $expectedRefund->id = 888;

        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context), new LineItemReductionCollection())
            ->willReturn($expectedRefund);

        $this->assertSame($expectedRefund, $this->service->createRefund(1, $context));
    }

    public function testMatchingAmountKeepsTheLineItemsWhenTheFallbackIsAllowed(): void
    {
        $this->givenThreeMugsForTen();
        $context = $this->refundAllowingFallback(6.67, new RefundLineItem('item-a', 2));

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    public function testFallbackDoesNotBypassTheQuantityLeft(): void
    {
        $this->givenThreeMugsForTen();
        $this->gateway->expects($this->never())->method('refund');
        $this->logger->expects($this->never())->method('warning');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage("Refund quantity 4 for item 'item-a' exceeds remaining quantity 3 in transaction 123.");

        $this->service->createRefund(1, $this->refundAllowingFallback(8.67, new RefundLineItem('item-a', 4)));
    }

    public function testFallbackHasNoEffectWithoutAnAmount(): void
    {
        $this->givenThreeMugsForTen();
        $context = $this->refundAllowingFallback(null, new RefundLineItem('item-a', 2));

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->once())
            ->method('refund')
            ->with(1, $this->identicalTo($context), $this->mugsReturned(2))
            ->willReturn(new Refund());

        $this->service->createRefund(1, $context);
    }

    public function testBrokenRequestIsRejectedNotSentAsAmountOnlyWhenTheFallbackIsAllowed(): void
    {
        // The reductions add up to 9.00 (-1.00 + 10.00), not the 9.01 asked, and the
        // fallback is allowed, but the negative quantity makes the request invalid.
        $transaction = $this->transactionWithItem(3, 1.00, 'EUR');
        $transaction->lineItems = [$this->lineItem('item-a', 3, 3.00), $this->lineItem('item-b', 1, 10.00)];
        $this->transactionService->method('getTransaction')->willReturn($transaction);

        $this->logger->expects($this->never())->method('warning');
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('cannot be negative');

        $this->service->createRefund(1, $this->refundAllowingFallback(
            9.01,
            new RefundLineItem('item-a', -1),
            new RefundLineItem('item-b', 1),
        ));
    }

    /**
     * @return array<string, array{StateEnum}>
     */
    public static function refundStateProvider(): array
    {
        return [
            'successful, with nothing left to refund' => [StateEnum::SUCCESSFUL],
            'pending' => [StateEnum::PENDING],
            'failed' => [StateEnum::FAILED],
        ];
    }

    #[DataProvider('refundStateProvider')]
    public function testARetryReturnsTheRefundTheTransactionAlreadyHas(StateEnum $state): void
    {
        $existing = $this->refundLeaving(7, $state, '2026-01-01T10:00:00+00:00');
        $existing->externalId = 'refund-1';
        $this->existingRefunds = [
            $this->refundLeaving(6, StateEnum::SUCCESSFUL, '2026-01-01T09:00:00+00:00', $this->lineItem('item-a', 1, 50.00)),
            $existing,
        ];
        $this->gateway->expects($this->never())->method('refund');

        $this->assertSame($existing, $this->service->createRefund(1, $this->amountOnly(50.00)));
    }

    public function testNothingIsRefundedWhenTheTransactionReportsNoCurrency(): void
    {
        $transaction = $this->transactionWithItem(1, 100.00, 'EUR');
        $transaction->currency = null;
        $this->transactionService->method('getTransaction')->willReturn($transaction);
        $this->gateway->expects($this->never())->method('refund');

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('Transaction 123 reports no currency.');

        $this->service->createRefund(1, new RefundContext(
            transactionId: 123,
            amount: 10.00,
            merchantReference: 'ref',
            type: TypeEnum::MERCHANT_INITIATED_ONLINE,
            externalId: 'refund-1',
        ));
    }
}
