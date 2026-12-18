<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\Exception\RefundException;
use Wallee\PluginCore\Refund\LineItem\LineItemReduction;
use Wallee\PluginCore\Refund\LineItem\LineItemReductionCollection;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\Type as RefundType;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\FailureReason as SdkFailureReason;
use Wallee\Sdk\Model\Label as SdkLabel;
use Wallee\Sdk\Model\LabelDescriptor as SdkLabelDescriptor;
use Wallee\Sdk\Model\LineItem as SdkLineItem;
use Wallee\Sdk\Model\Refund as SdkRefund;
use Wallee\Sdk\Model\RefundCreate as SdkRefundCreate;
use Wallee\Sdk\Model\RefundSearchResponse as SdkRefundSearchResponse;
use Wallee\Sdk\Model\RefundState as SdkRefundState;
use Wallee\Sdk\Model\Tax as SdkTax;
use Wallee\Sdk\Model\Transaction as SdkTransaction;
use Wallee\Sdk\Service\RefundsService as SdkRefundsService;

class RefundGatewayTest extends TestCase
{
    private RefundGateway $gateway;
    private MockObject|LoggerInterface $logger;
    private MockObject|SdkRefundsService $refundService;
    private MockObject|SdkProvider $sdkProvider;

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->refundService = $this->createMock(SdkRefundsService::class);

        $this->sdkProvider->method('getService')
            ->with(SdkRefundsService::class)
            ->willReturn($this->refundService);

        $this->gateway = new RefundGateway(
            $this->sdkProvider,
            $this->logger,
        );
    }

    /**
     * Wraps refunds in the paged response shape the SDK actually returns.
     *
     * @param list<SdkRefund> $refunds
     */
    private function searchResponse(array $refunds, bool $hasMore = false): SdkRefundSearchResponse
    {
        $response = new SdkRefundSearchResponse();
        $response->setData($refunds);
        $response->setHasMore($hasMore);

        return $response;
    }

    public function testFindByTransactionReturnsArrayOfRefunds(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(10);
        $sdkRefund->setAmount(50.0);
        $sdkRefund->setExternalId('ext-1');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);

        // V2: getPaymentRefundsSearch($space, filter, limit, offset, order, query)
        $this->refundService->expects($this->once())
            ->method('getPaymentRefundsSearch')
            ->with($spaceId, ['labels', 'lineItems', 'reducedLineItems', 'transaction'], 100, 0, null, "transaction.id:$transactionId")
            ->willReturn($this->searchResponse([$sdkRefund]));

        $results = $this->gateway->findByTransaction($spaceId, $transactionId, );

        $this->assertCount(1, $results, );
        $result = $results->first();
        $this->assertEquals(10, $result->id, );
        $this->assertEquals(50.0, $result->amount, );
        $this->assertEquals('SUCCESSFUL', $result->state->value, );
    }

    public function testFindByTransactionMapsLabels(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(11);
        $sdkRefund->setAmount(25.0);
        $sdkRefund->setExternalId('ext-11');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);

        $descriptor = new SdkLabelDescriptor();
        $descriptor->setId(1001);
        $sdkLabel = new SdkLabel();
        $sdkLabel->setDescriptor($descriptor);
        $sdkLabel->setContentAsString('VISA');
        $sdkRefund->setLabels([$sdkLabel]);

        $this->refundService->method('getPaymentRefundsSearch')
            ->willReturn($this->searchResponse([$sdkRefund]));

        $result = $this->gateway->findByTransaction($spaceId, $transactionId)->first();

        $this->assertCount(1, $result->labels);
        $this->assertSame(1001, $result->labels[0]->descriptorId);
        $this->assertSame('VISA', $result->labels[0]->content);
    }

    private function sdkLineItem(string $uniqueId, float $amountIncludingTax): SdkLineItem
    {
        $item = new SdkLineItem();
        $item->setUniqueId($uniqueId);
        $item->setSku($uniqueId);
        $item->setName($uniqueId);
        $item->setQuantity(1.0);
        $item->setAmountIncludingTax($amountIncludingTax);
        $item->setUnitPriceIncludingTax($amountIncludingTax);

        return $item;
    }

    public function testFindByTransactionMapsLineItemsAndReducedLineItems(): void
    {
        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(12);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-12');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);
        $sdkRefund->setLineItems([$this->sdkLineItem('product-1', 10.0)]);
        $sdkRefund->setReducedLineItems([
            $this->sdkLineItem('product-1', 40.0),
            $this->sdkLineItem('product-2', 25.0),
        ]);

        $this->refundService->method('getPaymentRefundsSearch')
            ->willReturn($this->searchResponse([$sdkRefund]));

        $result = $this->gateway->findByTransaction(1, 2)->first();

        $this->assertCount(1, $result->lineItems);
        $this->assertSame('product-1', $result->lineItems->first()->uniqueId);
        $this->assertCount(2, $result->reducedLineItems);
        $this->assertSame(['product-1', 'product-2'], array_map(
            static fn ($item) => $item->uniqueId,
            $result->reducedLineItems->all(),
        ));
    }

    public function testFindByTransactionKeepsReducedLineItemsNullWhenTheApiDoesNotReportThem(): void
    {
        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(13);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-13');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);

        $this->refundService->method('getPaymentRefundsSearch')
            ->willReturn($this->searchResponse([$sdkRefund]));

        $result = $this->gateway->findByTransaction(1, 2)->first();

        $this->assertNull($result->lineItems);
        $this->assertNull($result->reducedLineItems);
    }

    public function testFindByTransactionMapsAnEmptyReducedStateAsEmptyNotNull(): void
    {
        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(14);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-14');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);
        $sdkRefund->setReducedLineItems([]);

        $this->refundService->method('getPaymentRefundsSearch')
            ->willReturn($this->searchResponse([$sdkRefund]));

        $result = $this->gateway->findByTransaction(1, 2)->first();

        $this->assertNotNull($result->reducedLineItems);
        $this->assertCount(0, $result->reducedLineItems);
    }

    public function testFindByIdExpandsLabelsAndLineItems(): void
    {
        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(15);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-15');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);
        $sdkRefund->setReducedLineItems([$this->sdkLineItem('product-1', 40.0)]);

        $this->refundService->expects($this->once())
            ->method('getPaymentRefundsId')
            ->with(15, 1, ['labels', 'lineItems', 'reducedLineItems', 'transaction'])
            ->willReturn($sdkRefund);

        $result = $this->gateway->findById(1, 15);

        $this->assertCount(1, $result->reducedLineItems);
    }

    /**
     * A transaction can carry more refunds than one page holds, so the gateway
     * must keep asking until the API reports no more.
     */
    public function testFindByTransactionPagesUntilTheApiReportsNoMore(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $makeRefund = static function (int $id): SdkRefund {
            $refund = new SdkRefund();
            $refund->setId($id);
            $refund->setAmount(10.0);
            $refund->setExternalId("ext-$id");
            $refund->setState(SdkRefundState::SUCCESSFUL);

            return $refund;
        };

        $firstPage = $this->searchResponse([$makeRefund(1), $makeRefund(2)], true);
        $secondPage = $this->searchResponse([$makeRefund(3)], false);

        $this->refundService->expects($this->exactly(2))
            ->method('getPaymentRefundsSearch')
            ->willReturnCallback(
                function (int $space, $expand, int $limit, int $offset, $order, string $query) use ($spaceId, $transactionId, $firstPage, $secondPage) {
                    self::assertSame($spaceId, $space);
                    self::assertSame(100, $limit);
                    self::assertSame("transaction.id:$transactionId", $query);

                    // The second page must resume after the two records already read.
                    return $offset === 0 ? $firstPage : $secondPage;
                },
            );

        $results = $this->gateway->findByTransaction($spaceId, $transactionId);

        $this->assertCount(3, $results);
        $this->assertSame([1, 2, 3], array_map(static fn (Refund $refund) => $refund->id, $results->all()));
    }

    public function testFindByTransactionThrowsRefundExceptionOnError(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $this->refundService->expects($this->once())
            ->method('getPaymentRefundsSearch')
            ->willThrowException(new \Exception('Search failed'));

        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Failed to find refunds'));

        $this->expectException(RefundException::class);
        $this->gateway->findByTransaction($spaceId, $transactionId);
    }

    public function testLineItemTaxesAreRead(): void
    {
        $sdkTax = new SdkTax();
        $sdkTax->setTitle('VAT');
        $sdkTax->setRate(8.1);
        $sdkLineItem = new SdkLineItem();
        $sdkLineItem->setUniqueId('mug');
        $sdkLineItem->setName('Mug');
        $sdkLineItem->setQuantity(1.0);
        $sdkLineItem->setAmountIncludingTax(10.0);
        $sdkLineItem->setUnitPriceIncludingTax(10.0);
        $untitledTax = new SdkTax();
        $untitledTax->setRate(2.6);
        $sdkLineItem->setTaxes([$sdkTax, $untitledTax]);
        $sdkRefund = $this->sdkRefund(20, $this->sdkTransaction(2, 'CHF'));
        $sdkRefund->setReducedLineItems([$sdkLineItem]);
        $this->refundService->method('getPaymentRefundsId')->willReturn($sdkRefund);

        $taxes = $this->gateway->findById(1, 20)->reducedLineItems->first()->getTaxes();

        $this->assertEquals([
            new Tax('VAT', 8.1),
            new Tax('Tax', 2.6),
        ], $taxes);
    }

    public function testRefundDelegatesToServiceAndMapsResult(): void
    {
        $spaceId = 1;
        $transaction = new Transaction();
        $transaction->id = 2;

        $context = new RefundContext(
            $transaction->id,
            10.0,
            'ref-1',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        );

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(20);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-2');
        $sdkRefund->setState(SdkRefundState::PENDING);

        // V2: postPaymentRefunds($space, $create)
        $this->refundService->expects($this->once())
            ->method('postPaymentRefunds')
            ->with($this->equalTo($spaceId), $this->callback(function (SdkRefundCreate $create) use ($context) {
                return $create->getTransaction() === $context->transactionId &&
                    $create->getAmount() === $context->amount &&
                    $create->getMerchantReference() === $context->merchantReference;
            }))
            ->willReturn($sdkRefund);

        $result = $this->gateway->refund($spaceId, $context, new LineItemReductionCollection());

        $this->assertInstanceOf(Refund::class, $result);
        $this->assertEquals(20, $result->id);
        $this->assertEquals(10.0, $result->amount);
    }

    /**
     * @return array<string, array{float|null}>
     */
    public static function refundAmountProvider(): array
    {
        return [
            'a given amount is set' => [6.67],
            'a null amount is left out, for the API to compute' => [null],
        ];
    }

    #[DataProvider('refundAmountProvider')]
    public function testRefundSetsTheAmountOnlyWhenGiven(?float $amount): void
    {
        $context = new RefundContext(
            2,
            $amount,
            'ref-1',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(new RefundLineItem('item-a', 2)),
        );

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(21);
        $sdkRefund->setAmount(6.67);
        $sdkRefund->setExternalId('ext-1');
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);

        $this->refundService->expects($this->once())
            ->method('postPaymentRefunds')
            ->with(
                $this->equalTo(1),
                $this->callback(fn (SdkRefundCreate $create) => $create->getAmount() === $amount
                    && array_map(
                        static fn ($reduction): array => [
                            $reduction->getLineItemUniqueId(),
                            $reduction->getQuantityReduction(),
                            $reduction->getUnitPriceReduction(),
                        ],
                        $create->getReductions(),
                    ) === [['item-a', 2.0, 0.0], ['discount-1', 0.0, -0.33]]),
            )
            ->willReturn($sdkRefund);

        $this->assertSame(6.67, $this->gateway->refund(1, $context, new LineItemReductionCollection(
            new LineItemReduction('item-a', 2.0, 0.0),
            new LineItemReduction('discount-1', 0.0, -0.33),
        ))->amount);
    }

    /**
     * The API recognises a retried refund by its external ID, so it must be sent unchanged.
     */
    public function testRefundSendsTheExternalId(): void
    {
        $spaceId = 1;
        $transaction = new Transaction();
        $transaction->id = 2;

        $context = new RefundContext(
            $transaction->id,
            10.0,
            'ref-1',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'shop-retry-key-1',
            new RefundLineItemCollection(),
        );

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(21);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('shop-retry-key-1');
        $sdkRefund->setState(SdkRefundState::PENDING);

        $this->refundService->expects($this->once())
            ->method('postPaymentRefunds')
            ->with(
                $this->equalTo($spaceId),
                $this->callback(fn (SdkRefundCreate $create) => $create->getExternalId() === 'shop-retry-key-1'),
            )
            ->willReturn($sdkRefund);

        $this->gateway->refund($spaceId, $context, new LineItemReductionCollection());
    }

    public function testRefundMapsFailureReason(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $context = new RefundContext(
            $transactionId,
            10.0,
            'ref-fail',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        );

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription([
            'en-US' => 'Insufficient funds',
            'de-DE' => 'Unzureichende Deckung',
        ]);

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(40);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-fail');
        $sdkRefund->setState(SdkRefundState::FAILED);
        $sdkRefund->setFailureReason($failureReason);

        $this->refundService->expects($this->once())
            ->method('postPaymentRefunds')
            ->willReturn($sdkRefund);

        $result = $this->gateway->refund($spaceId, $context, new LineItemReductionCollection());

        $this->assertNotNull($result->failureReason);
        $this->assertSame('Insufficient funds', $result->failureReason->localize('en-US'));
        $this->assertSame('Unzureichende Deckung', $result->failureReason->localize('de-DE'));
    }

    public function testRefundFailedOnIsMapped(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $context = new RefundContext(
            $transactionId,
            10.0,
            'ref-dates',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        );

        $createdOn = new \DateTime('2026-01-15T10:00:00+00:00');
        $failedOn = new \DateTime('2026-01-15T10:30:00+00:00');

        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(41);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-dates');
        $sdkRefund->setState(SdkRefundState::FAILED);
        $sdkRefund->setCreatedOn($createdOn);
        $sdkRefund->setFailedOn($failedOn);

        $this->refundService->expects($this->once())
            ->method('postPaymentRefunds')
            ->willReturn($sdkRefund);

        $result = $this->gateway->refund($spaceId, $context, new LineItemReductionCollection());

        $this->assertInstanceOf(\DateTimeImmutable::class, $result->failedOn);
        $this->assertSame($failedOn->getTimestamp(), $result->failedOn->getTimestamp());
        $this->assertInstanceOf(\DateTimeImmutable::class, $result->createdOn);
        $this->assertSame($createdOn->getTimestamp(), $result->createdOn->getTimestamp());
    }

    public function testRefundMarksConnectionExceptionAsRetryable(): void
    {
        $context = new RefundContext(
            2,
            10.0,
            'ref-retry',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        );

        $this->refundService->method('postPaymentRefunds')
            ->willThrowException(new ApiException('Connection failed', 0));

        try {
            $this->gateway->refund(1, $context, new LineItemReductionCollection());
            $this->fail('Expected a RefundException to be thrown.');
        } catch (RefundException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testRefundDoesNotMarkGenericFailureAsRetryable(): void
    {
        $context = new RefundContext(
            2,
            10.0,
            'ref-no-retry',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        );

        $this->refundService->method('postPaymentRefunds')
            ->willThrowException(new \RuntimeException('Something else went wrong.'));

        try {
            $this->gateway->refund(1, $context, new LineItemReductionCollection());
            $this->fail('Expected a RefundException to be thrown.');
        } catch (RefundException $e) {
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testCurrencyIsMappedFromEmbeddedTransactionOnCreate(): void
    {
        $this->refundService->expects($this->once())->method('postPaymentRefunds')
            ->with(1, $this->isInstanceOf(SdkRefundCreate::class), ['labels', 'lineItems', 'reducedLineItems', 'transaction'])
            ->willReturn($this->sdkRefund(20, $this->sdkTransaction(2, 'CHF')));

        $result = $this->gateway->refund(1, new RefundContext(
            2,
            10.0,
            'ref-currency',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        ), new LineItemReductionCollection());

        $this->assertEquals(new CurrencyCode('CHF'), $result->currency);
    }

    public function testCurrencyIsMappedFromEmbeddedTransactionOnRead(): void
    {
        $this->refundService->method('getPaymentRefundsId')->willReturn($this->sdkRefund(20, $this->sdkTransaction(2, 'EUR')));

        $this->assertEquals(new CurrencyCode('EUR'), $this->gateway->findById(1, 20)->currency);
    }

    public function testCurrencyIsMappedFromEmbeddedTransactionOnSearch(): void
    {
        $this->refundService->method('getPaymentRefundsSearch')->willReturn($this->searchResponse([
            $this->sdkRefund(20, $this->sdkTransaction(2, 'KWD')),
            $this->sdkRefund(21, $this->sdkTransaction(2, 'KWD')),
        ]));

        $currencies = array_map(
            static fn (Refund $refund): ?string => $refund->currency?->value,
            $this->gateway->findByTransaction(1, 2)->all(),
        );

        $this->assertSame(['KWD', 'KWD'], $currencies);
    }

    public function testCurrencyIsNullWhenTheEmbeddedTransactionIsMissing(): void
    {
        $this->refundService->method('getPaymentRefundsSearch')->willReturn($this->searchResponse([$this->sdkRefund(20, null)]));
        $this->refundService->method('getPaymentRefundsId')->willReturn($this->sdkRefund(21, null));
        $this->refundService->method('postPaymentRefunds')->willReturn($this->sdkRefund(22, null));

        $this->assertNull($this->gateway->findByTransaction(1, 2)->first()->currency);
        $this->assertNull($this->gateway->findById(1, 21)->currency);
        $this->assertNull($this->gateway->refund(1, new RefundContext(
            2,
            10.0,
            'ref-no-transaction',
            RefundType::MERCHANT_INITIATED_ONLINE,
            'refund-1',
            new RefundLineItemCollection(),
        ), new LineItemReductionCollection())->currency);
    }

    public function testCurrencyIsNullWhenTheTransactionReportsNoCurrency(): void
    {
        // Without expanding the transaction, the API reports only its ID.
        $this->refundService->method('getPaymentRefundsId')->willReturn($this->sdkRefund(20, $this->sdkTransaction(2, null)));
        $this->refundService->method('getPaymentRefundsSearch')->willReturn($this->searchResponse([$this->sdkRefund(21, $this->sdkTransaction(2, null))]));

        $this->assertNull($this->gateway->findById(1, 20)->currency);
        $this->assertNull($this->gateway->findByTransaction(1, 2)->first()->currency);
    }

    private function sdkRefund(int $id, ?SdkTransaction $transaction): SdkRefund
    {
        $sdkRefund = new SdkRefund();
        $sdkRefund->setId($id);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId("ext-{$id}");
        $sdkRefund->setState(SdkRefundState::SUCCESSFUL);
        if ($transaction !== null) {
            $sdkRefund->setTransaction($transaction);
        }

        return $sdkRefund;
    }

    private function sdkTransaction(int $id, ?string $currency): SdkTransaction
    {
        $transaction = new SdkTransaction();
        $transaction->setId($id);
        if ($currency !== null) {
            $transaction->setCurrency($currency);
        }

        return $transaction;
    }
}
