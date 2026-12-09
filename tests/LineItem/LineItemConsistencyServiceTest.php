<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\LineItem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\LineItem\Exception\LineItemConsistencyException;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\LineItem\RoundingStrategy;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Settings\SettingsProviderInterface;

class LineItemConsistencyServiceTest extends TestCase
{
    private function createService(
        bool $enabled = true,
        RoundingStrategy $strategy = RoundingStrategy::BY_LINE_ITEM,
        ?LoggerInterface $logger = null,
        ?int $maxMinorUnits = null,
    ): LineItemConsistencyService {
        $provider = $this->createMock(SettingsProviderInterface::class);
        $provider->method('getLineItemConsistencyEnabled')->willReturn($enabled);
        $provider->method('getLineItemRoundingStrategy')->willReturn($strategy);
        $provider->method('getLineItemConsistencyMaxMinorUnits')->willReturn($maxMinorUnits);

        $settings = new Settings($provider);

        $logger = $logger ?? $this->createMock(LoggerInterface::class);

        return new LineItemConsistencyService($settings, $logger);
    }

    public function testPerfectMatchNeedsNoAdjustment(): void
    {
        $service = $this->createService();

        $item = new LineItem();
        $item->uniqueId = '1';
        $item->sku = 'SKU1';
        $item->name = 'Product';
        $item->quantity = 1;
        $item->amountIncludingTax = 10.00;

        $result = $service->ensureConsistency([$item], 10.00, 'CHF');

        $this->assertCount(1, $result);
    }

    public function testSmallDiscrepancyAddsAdjustment(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with(
                $this->stringContains("Line item discrepancy detected; appending 'Rounding Adjustment' line item to satisfy gateway validation."),
                [
                    'domain' => 'transaction',
                    'subdomain' => 'checkout',
                    'source' => 'core',
                    'expectedAmount' => 10.00,
                    'calculatedAmount' => 9.98,
                    'difference' => 0.02,
                    'spaceId' => null,
                    'transactionId' => null,
                ],
            );

        $service = $this->createService(
            true,
            RoundingStrategy::BY_LINE_ITEM,
            $logger,
        );

        $item = new LineItem();
        $item->uniqueId = '1';
        $item->sku = 'SKU1';
        $item->name = 'Product';
        $item->quantity = 1;
        $item->amountIncludingTax = 9.98;

        // Expected 10.00, but item is 9.98 (Difference: 0.02)
        $result = $service->ensureConsistency([$item], 10.00, 'CHF');

        $this->assertCount(2, $result);

        $items = $result->all();
        $adjustment = end($items);
        $this->assertEquals('rounding-adjustment', $adjustment->sku);
        $this->assertEquals(0.02, $adjustment->amountIncludingTax);
        $this->assertEquals(LineItem::TYPE_FEE, $adjustment->type);
    }

    public function testNegativeAdjustment(): void
    {
        $service = $this->createService();

        $item = new LineItem();
        $item->amountIncludingTax = 10.02;

        // Expected 10.00, but item is 10.02 (Difference: -0.02)
        $result = $service->ensureConsistency([$item], 10.00, 'CHF');

        $this->assertCount(2, $result);
        $items = $result->all();
        $adjustment = end($items);
        $this->assertEquals(-0.02, $adjustment->amountIncludingTax);
        $this->assertEquals(LineItem::TYPE_DISCOUNT, $adjustment->type);
    }

    public function testLargeDiscrepancyThrowsException(): void
    {
        $service = $this->createService();

        $item = new LineItem();
        $item->amountIncludingTax = 5.00;

        $this->expectException(LineItemConsistencyException::class);

        $this->expectExceptionMessage('exceeds safety threshold');

        $service->ensureConsistency([$item], 10.00, 'CHF');
    }

    public function testDisabledConsistencyThrowsExceptionOnMismatch(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains("Line item discrepancy detected but consistency enforcement is DISABLED."),
                [
                    'domain' => 'transaction',
                    'subdomain' => 'checkout',
                    'source' => 'core',
                    'expectedAmount' => 10.00,
                    'calculatedAmount' => 9.99,
                    'difference' => 0.01,
                    'spaceId' => null,
                    'transactionId' => null,
                ],
            );

        $service = $this->createService(
            false,
            RoundingStrategy::BY_LINE_ITEM,
            $logger,
        );

        $item = new LineItem();
        $item->amountIncludingTax = 9.99;

        $this->expectException(LineItemConsistencyException::class);

        $service->ensureConsistency([$item], 10.00, 'CHF');
    }


    public function testSanitizeNegativeLineItemsNoChangeForPositiveSum(): void
    {
        $service = $this->createService();
        $item = new LineItem();
        $item->amountIncludingTax = 100.00;
        $item->type = LineItem::TYPE_PRODUCT;

        $result = $service->sanitizeNegativeLineItems([$item]);
        $this->assertEquals(100.00, $result->all()[0]->amountIncludingTax, );
    }

    public function testSanitizeNegativeLineItemsAdjustsDiscount(): void
    {
        $service = $this->createService();

        $item1 = new LineItem();
        $item1->amountIncludingTax = 100.00;
        $item1->type = LineItem::TYPE_PRODUCT;

        $item2 = new LineItem();
        $item2->amountIncludingTax = -150.00;
        $item2->type = LineItem::TYPE_DISCOUNT;

        $result = $service->sanitizeNegativeLineItems([$item1, $item2]);

        $this->assertEquals(100.00, $result->all()[0]->amountIncludingTax, );
        $this->assertEquals(-100.00, $result->all()[1]->amountIncludingTax, ); // Adjusted to -100
    }

    public function testSanitizeNegativeLineItemsAdjustsMultipleDiscounts(): void
    {
        $service = $this->createService();

        $item1 = new LineItem();
        $item1->amountIncludingTax = 100.00;
        $item1->type = LineItem::TYPE_PRODUCT;

        $item2 = new LineItem();
        $item2->amountIncludingTax = -100.00;
        $item2->type = LineItem::TYPE_DISCOUNT;

        $item3 = new LineItem();
        $item3->amountIncludingTax = -100.00;
        $item3->type = LineItem::TYPE_DISCOUNT;

        $result = $service->sanitizeNegativeLineItems([$item1, $item2, $item3]);

        $this->assertEquals(100.00, $result->all()[0]->amountIncludingTax, );
        // Factor = (-200 - (-100)) / -200 = -100 / -200 = 0.5
        // New amounts = -100 * 0.5 = -50
        $this->assertEquals(-50.00, $result->all()[1]->amountIncludingTax, );
        $this->assertEquals(-50.00, $result->all()[2]->amountIncludingTax, );
    }

    public function testSanitizeNegativeLineItemsOnlyAdjustsDiscountType(): void
    {
        $service = $this->createService();

        $item1 = new LineItem();
        $item1->amountIncludingTax = 50.00;
        $item1->type = LineItem::TYPE_PRODUCT;

        $item2 = new LineItem();
        $item2->amountIncludingTax = -100.00;
        $item2->type = LineItem::TYPE_FEE; // Not a discount

        // Total = -50. No discount to heal.
        $result = $service->sanitizeNegativeLineItems([$item1, $item2]);

        $this->assertEquals(-100.00, $result->all()[1]->amountIncludingTax, ); // Should NOT be changed
    }

    public function testSanitizeNegativeLineItemsZeroesPureNegativeDiscount(): void
    {
        $service = $this->createService();

        $item1 = new LineItem();
        $item1->amountIncludingTax = -100.00;
        $item1->type = LineItem::TYPE_DISCOUNT;

        $result = $service->sanitizeNegativeLineItems([$item1]);

        $this->assertEquals(0.00, $result->all()[0]->amountIncludingTax, );
    }

    /**
     * @return array<string, array{string, float, float}>
     */
    public static function gapWithinTheDefaultCapProvider(): array
    {
        return [
            'EUR 0.10' => ['EUR', 10.00, 10.10],
            'EUR -0.10' => ['EUR', 10.10, 10.00],
            'JPY 1' => ['JPY', 1000.0, 1001.0],
            'JPY 10' => ['JPY', 1000.0, 1010.0],
            'BHD 0.010' => ['BHD', 10.000, 10.010],
        ];
    }

    #[DataProvider('gapWithinTheDefaultCapProvider')]
    public function testAGapUpToTenMinorUnitsIsBalanced(string $currency, float $itemAmount, float $expectedTotal): void
    {
        $item = new LineItem();
        $item->amountIncludingTax = $itemAmount;

        $items = $this->createService()->ensureConsistency([$item], $expectedTotal, $currency)->all();

        $this->assertCount(2, $items);
        $this->assertSame('rounding-adjustment', $items[1]->uniqueId);
        $this->assertEqualsWithDelta($expectedTotal - $itemAmount, $items[1]->amountIncludingTax, 0.0000001);
    }

    /**
     * @return array<string, array{string, float, float, string}>
     */
    public static function gapAboveTheDefaultCapProvider(): array
    {
        return [
            'EUR 0.11' => ['EUR', 10.00, 10.11, 'Rounding difference (0.11 EUR) exceeds safety threshold (0.10 EUR).'],
            'JPY 11' => ['JPY', 1000.0, 1011.0, 'Rounding difference (11 JPY) exceeds safety threshold (10 JPY).'],
            'BHD 0.011' => ['BHD', 10.000, 10.011, 'Rounding difference (0.011 BHD) exceeds safety threshold (0.010 BHD).'],
        ];
    }

    #[DataProvider('gapAboveTheDefaultCapProvider')]
    public function testAGapAboveTenMinorUnitsIsRejected(string $currency, float $itemAmount, float $expectedTotal, string $message): void
    {
        $item = new LineItem();
        $item->amountIncludingTax = $itemAmount;

        $this->expectException(LineItemConsistencyException::class);
        $this->expectExceptionMessage($message);

        $this->createService()->ensureConsistency([$item], $expectedTotal, $currency);
    }

    public function testAConfiguredHigherCapAllowsALargerGap(): void
    {
        $item = new LineItem();
        $item->amountIncludingTax = 10.00;

        $items = $this->createService(maxMinorUnits: 50)->ensureConsistency([$item], 10.50, 'EUR')->all();

        $this->assertCount(2, $items);
        $this->assertEqualsWithDelta(0.50, $items[1]->amountIncludingTax, 0.0000001);
    }

    public function testAConfiguredCapAlsoRejectsAboveIt(): void
    {
        $item = new LineItem();
        $item->amountIncludingTax = 10.00;

        $this->expectException(LineItemConsistencyException::class);
        $this->expectExceptionMessage('Rounding difference (0.51 EUR) exceeds safety threshold (0.50 EUR).');

        $this->createService(maxMinorUnits: 50)->ensureConsistency([$item], 10.51, 'EUR');
    }

    public function testANegativeCapIsRejected(): void
    {
        $item = new LineItem();
        $item->amountIncludingTax = 10.00;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The line item consistency cap must not be negative, -1 given.');

        $this->createService(maxMinorUnits: -1)->ensureConsistency([$item], 10.01, 'EUR');
    }

    public function testDisabledConsistencyRejectsEvenAOneMinorUnitGapInAZeroDecimalCurrency(): void
    {
        $item = new LineItem();
        $item->amountIncludingTax = 1000.0;

        $this->expectException(LineItemConsistencyException::class);
        $this->expectExceptionMessage('auto-correction is DISABLED');

        $this->createService(enabled: false)->ensureConsistency([$item], 1001.0, 'JPY');
    }
}
