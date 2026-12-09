<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Refund;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\RefundCalculator;

class RefundCalculatorTest extends TestCase
{
    /**
     * Values confirmed against the API in the sandbox.
     *
     * @return array<string, array{0: float, 1: float, 2: float, 3: float, 4: string, 5: float}>
     */
    public static function apiValuations(): array
    {
        // quantity, line total, returned quantity, unit price reduction, currency, expected
        return [
            '3 / 10.00, return 2' => [3, 10.00, 2, 0.0, 'EUR', 6.67],
            '3 / 10.00, return 1' => [3, 10.00, 1, 0.0, 'EUR', 3.33],
            '2 / 6.67, return 1 (second of three)' => [2, 6.67, 1, 0.0, 'EUR', 3.34],
            '1 / 3.33, return 1 (third of three)' => [1, 3.33, 1, 0.0, 'EUR', 3.33],
            '2 / 100.00, unit price -10.00, none returned' => [2, 100.00, 0, 10.00, 'EUR', 20.00],
            '2 / 100.00, return 1, unit price -10.00' => [2, 100.00, 1, 10.00, 'EUR', 60.00],
            'JPY 3 / 1000, return 1' => [3, 1000, 1, 0.0, 'JPY', 333.0],
        ];
    }

    /**
     * The line as it stands now: quantity and total, with the unit price the API would report.
     */
    private function makeLine(float $quantity, float $amountIncludingTax): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = 'sku-123';
        $item->quantity = $quantity;
        $item->amountIncludingTax = $amountIncludingTax;
        $item->unitPriceIncludingTax = $quantity > 0 ? round($amountIncludingTax / $quantity, 2) : 0.0;

        return $item;
    }
    private function makeLineItem(float $quantity, float $unitPriceIncludingTax): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = 'sku-123';
        $item->quantity = $quantity;
        $item->unitPriceIncludingTax = $unitPriceIncludingTax;
        $item->amountIncludingTax = $quantity * $unitPriceIncludingTax;

        return $item;
    }

    #[DataProvider('apiValuations')]
    public function testAReturnedUnitIsWorthItsShareOfTheLineTotal(
        float $quantity,
        float $amount,
        float $returnedQuantity,
        float $unitPriceReduction,
        string $currencyCode,
        float $expected,
    ): void {
        $reduction = new RefundLineItem('sku-123', returnedQuantity: $returnedQuantity, unitPriceReduction: $unitPriceReduction);

        $this->assertSame($expected, RefundCalculator::calculateReduction($this->makeLine($quantity, $amount), $reduction, $currencyCode));
    }

    public function testCombinedReturnAndPriceReduction(): void
    {
        // 1 of 3 units returned at 25.00, remaining 2 units get a 5.00 reduction each.
        $originalItem = $this->makeLineItem(quantity: 3, unitPriceIncludingTax: 25.00);
        $reduction = new RefundLineItem('sku-123', returnedQuantity: 1, unitPriceReduction: 5.00);

        $total = RefundCalculator::calculateReduction($originalItem, $reduction, 'EUR');

        $this->assertSame(35.00, $total); // (1 * 25.00) + (2 * 5.00)
    }

    public function testFullyReturnedItemUsesOnlyTheUnitPrice(): void
    {
        $originalItem = $this->makeLineItem(quantity: 2, unitPriceIncludingTax: 150.00);
        $reduction = new RefundLineItem('sku-123', returnedQuantity: 2, unitPriceReduction: 0.0);

        $total = RefundCalculator::calculateReduction($originalItem, $reduction, 'EUR');

        $this->assertSame(300.00, $total);
    }

    public function testPartialReturnWithNoAdditionalReduction(): void
    {
        // 1 of 2 units returned at full price, remaining unit untouched.
        $originalItem = $this->makeLineItem(quantity: 2, unitPriceIncludingTax: 150.00);
        $reduction = new RefundLineItem('sku-123', returnedQuantity: 1, unitPriceReduction: 0.0);

        $total = RefundCalculator::calculateReduction($originalItem, $reduction, 'EUR');

        $this->assertSame(150.00, $total);
    }

    public function testPriceReductionWithNoUnitsReturned(): void
    {
        // 2 units, no stock returned, but a 10.00 per-unit price reduction on
        // the 2 remaining units => 20.00 total, matching docs/3-Post-Payment/Refund.md.
        $originalItem = $this->makeLineItem(quantity: 2, unitPriceIncludingTax: 150.00);
        $reduction = new RefundLineItem('sku-123', returnedQuantity: 0, unitPriceReduction: 10.00);

        $total = RefundCalculator::calculateReduction($originalItem, $reduction, 'EUR');

        $this->assertSame(20.00, $total);
    }

    public function testRefundingOneUnitAtATimeAddsUpToTheLineTotal(): void
    {
        $remaining = [3.0, 10.00];
        $refunded = [];
        foreach ([1, 2, 3] as $ignored) {
            $amount = RefundCalculator::calculateReduction(
                $this->makeLine(...$remaining),
                new RefundLineItem('sku-123', returnedQuantity: 1, unitPriceReduction: 0.0),
                'EUR',
            );
            $refunded[] = $amount;
            // The API re-prices the remaining line after each refund.
            $remaining = [$remaining[0] - 1, round($remaining[1] - $amount, 2)];
        }

        $this->assertSame([3.33, 3.34, 3.33], $refunded);
        $this->assertSame(10.00, round(array_sum($refunded), 2));
    }

    public function testWithoutQuantityOnlyTheUnitPriceReductionCounts(): void
    {
        // A line with quantity 0 has no share to return: the line total is ignored (no division
        // by zero) and only the unit price term applies, which is 0 with no units kept.
        $line = $this->makeLine(0, 10.00);

        $this->assertSame(0.0, RefundCalculator::calculateReduction($line, new RefundLineItem('sku-123', returnedQuantity: 0, unitPriceReduction: 5.00), 'EUR'));
    }

    public function testZeroQuantityAndZeroReductionYieldsZero(): void
    {
        $originalItem = $this->makeLineItem(quantity: 1, unitPriceIncludingTax: 50.00);
        $reduction = new RefundLineItem('sku-123', returnedQuantity: 0, unitPriceReduction: 0.0);

        $total = RefundCalculator::calculateReduction($originalItem, $reduction, 'EUR');

        $this->assertSame(0.0, $total);
    }
}
