<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Refund;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\LineItem\LineItemReduction;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\RefundCalculator;
use Wallee\PluginCore\Tax\Tax;

class RefundCalculatorTest extends TestCase
{
    /**
     * @param LineItem[] $lineItems
     * @return array{float, list<array{string, float, float}>} The amount and the reductions.
     */
    private function calculate(array $lineItems, RefundLineItem ...$refundItems): array
    {
        return $this->calculateIn('CHF', $lineItems, ...$refundItems);
    }

    /**
     * @param LineItem[] $lineItems
     * @return array{float, list<array{string, float, float}>} The amount and the reductions.
     */
    private function calculateIn(string $currency, array $lineItems, RefundLineItem ...$refundItems): array
    {
        $calculator = new RefundCalculator(new LineItemCollection(...$lineItems), new CurrencyCode($currency), 123);
        $reductions = $calculator->calculateReductions(new RefundLineItemCollection(...$refundItems));

        return [
            $calculator->calculateAmount($reductions),
            array_map(
                static fn (LineItemReduction $reduction): array => [$reduction->uniqueId, $reduction->quantity, $reduction->unitPrice],
                $reductions->all(),
            ),
        ];
    }

    private static function discount(string $uniqueId, float $amount, ?float $taxRate = null): LineItem
    {
        return self::line($uniqueId, 1, $amount, $taxRate, LineItem::TYPE_DISCOUNT);
    }

    private static function line(
        string $uniqueId,
        float $quantity,
        float $amount,
        ?float $taxRate = null,
        string $type = LineItem::TYPE_PRODUCT,
    ): LineItem {
        $item = new LineItem();
        $item->uniqueId = $uniqueId;
        $item->type = $type;
        $item->quantity = $quantity;
        $item->amountIncludingTax = $amount;
        if ($taxRate !== null) {
            // Shops may name the same tax differently on a discount.
            $item->addTax(new Tax($type === LineItem::TYPE_DISCOUNT ? 'Discount tax' : 'VAT', $taxRate));
        }

        return $item;
    }

    /**
     * Values confirmed against the API in the sandbox.
     *
     * @return array<string, array{string, float, float, float, float|null, float, list<array{string, float, float}>}>
     */
    public static function lineProvider(): array
    {
        // currency, quantity, line total, returned quantity, amount, expected amount, expected reductions
        return [
            '2 of 3 units for 10.00' => ['CHF', 3, 10.00, 2, null, 6.67, [['a', 2.0, 0.0]]],
            '1 of 3 units for 10.00' => ['CHF', 3, 10.00, 1, null, 3.33, [['a', 1.0, 0.0]]],
            'no decimals' => ['JPY', 3, 1000, 1, null, 333.0, [['a', 1.0, 0.0]]],
            'the amount is the price of the unit' => ['CHF', 2, 20.00, 1, 10.00, 10.00, [['a', 1.0, 0.0]]],
            'more than the unit: the rest comes off the unit kept' => ['CHF', 2, 20.00, 1, 12.00, 12.00, [['a', 1.0, 2.0]]],
            'less than the unit: the units cannot be recorded' => ['CHF', 2, 20.00, 1, 8.00, 8.00, [['a', 0.0, 4.0]]],
            'an amount without units' => ['CHF', 2, 20.00, 0, 5.00, 5.00, [['a', 0.0, 2.5]]],
            'an amount that does not divide evenly' => ['CHF', 3, 30.00, 0, 10.00, 10.00, [['a', 0.0, 3.33333333]]],
            'the whole line by amount' => ['CHF', 3, 10.00, 0, 10.00, 10.00, [['a', 0.0, 3.33333333]]],
            'a unit and all the rest: never above the unit price' => ['CHF', 3, 10.00, 1, 10.00, 10.00, [['a', 1.0, 3.33333333]]],
            'the amount is rounded to the currency' => ['CHF', 1, 10.00, 0, 3.333, 3.33, [['a', 0.0, 3.33]]],
            'units returned without any money back' => ['CHF', 2, 20.00, 1, 0.0, 0.0, []],
            'neither units nor an amount' => ['CHF', 2, 20.00, 0, null, 0.0, []],
            'a free item' => ['CHF', 1, 0.0, 1, null, 0.0, [['a', 1.0, 0.0]]],
        ];
    }

    /**
     * @return array<string, array{float, list<array{string, float, float}>}>
     */
    public static function roundingDifferenceProvider(): array
    {
        return [
            'one cent less' => [35.99, [['a', 1.0, 0.0], ['coupon', 0.0, -4.01]]],
            'one cent more' => [36.01, [['a', 1.0, 0.0], ['coupon', 0.0, -3.99]]],
            'two cents are not rounding' => [35.98, [['a', 0.0, 17.99]]],
        ];
    }

    public function testACreditNoteAmountAfterTheDiscountKeepsTheUnits(): void
    {
        // The shop's credit note gives back 18.00 for a 20.00 unit: 2.00 is its share of the coupon.
        $lines = [self::line('a', 2, 40.00), self::line('b', 1, 60.00), self::discount('coupon', -10.00)];

        $this->assertSame(
            [18.00, [['a', 1.0, 0.0], ['coupon', 0.0, -2.0]]],
            $this->calculate($lines, new RefundLineItem('a', 1, 18.00)),
        );
    }

    public function testADiscountAbsorbsNoMoreThanIsLeftOfIt(): void
    {
        $lines = [self::line('a', 1, 10.00), self::discount('coupon', -3.33)];

        $this->assertSame([6.66, [['a', 0.0, 6.66]]], $this->calculate($lines, new RefundLineItem('a', 1, 6.66)));
    }

    public function testADiscountAlreadyRefundedIsIgnored(): void
    {
        $lines = [self::line('a', 1, 10.00), self::line('coupon', 0, 0.0, null, LineItem::TYPE_DISCOUNT)];

        $this->assertSame([10.00, [['a', 1.0, 0.0]]], $this->calculate($lines, new RefundLineItem('a', 1)));
    }

    public function testADiscountBelongsToTheProductsWithTheSameTaxRate(): void
    {
        $lines = [
            self::line('shirt', 1, 40.00, 8.1),
            self::line('book', 1, 20.00, 2.6),
            self::discount('coupon-8.1', -4.00, 8.1),
            self::discount('coupon-2.6', -2.00, 2.6),
        ];

        $this->assertSame(
            [18.00, [['book', 1.0, 0.0], ['coupon-2.6', 1.0, 0.0]]],
            $this->calculate($lines, new RefundLineItem('book', 1)),
        );
    }

    public function testADiscountLineNamedByTheShopIsRefundedAsTheShopSays(): void
    {
        $lines = [self::line('a', 2, 40.00), self::line('b', 1, 60.00), self::discount('coupon', -10.00)];

        $this->assertSame(
            [15.00, [['a', 1.0, 0.0], ['coupon', 0.0, -5.0]]],
            $this->calculate($lines, new RefundLineItem('a', 1), new RefundLineItem('coupon', amount: -5.00)),
        );
        $this->assertSame(
            [20.00, [['a', 1.0, 0.0]]],
            $this->calculate($lines, new RefundLineItem('a', 1), new RefundLineItem('coupon')),
        );
    }

    public function testADiscountNeverTakesMoreThanTheUnitsAreWorth(): void
    {
        // A voucher that also paid for part of the shipping.
        $lines = [
            self::line('a', 1, 40.00),
            self::line('shipping', 1, 10.00, null, LineItem::TYPE_SHIPPING),
            self::discount('voucher', -45.00),
        ];

        $this->assertSame(
            [0.0, [['a', 1.0, 0.0], ['voucher', 0.0, -40.0]]],
            $this->calculate($lines, new RefundLineItem('a', 1)),
        );
    }

    public function testADiscountWithoutAMatchingTaxRateBelongsToEveryProduct(): void
    {
        $lines = [self::line('shirt', 1, 40.00, 8.1), self::line('book', 1, 20.00, 2.6), self::discount('coupon', -6.00)];

        $this->assertSame(
            [18.00, [['book', 1.0, 0.0], ['coupon', 0.0, -2.0]]],
            $this->calculate($lines, new RefundLineItem('book', 1)),
        );
    }

    public function testALineItemNamedTwiceIsRejected(): void
    {
        $this->expectException(InvalidRefundException::class);
        $this->expectExceptionMessage('A refund for transaction 123 names the same line item twice.');

        $this->calculate([self::line('a', 2, 20.00)], new RefundLineItem('a', 1), new RefundLineItem('a', amount: 5.00));
    }

    public function testAReturnedUnitTakesItsShareOfTheDiscount(): void
    {
        $lines = [self::line('a', 2, 40.00), self::line('b', 1, 60.00), self::discount('coupon', -10.00)];

        $this->assertSame(
            [18.00, [['a', 1.0, 0.0], ['coupon', 0.0, -2.0]]],
            $this->calculate($lines, new RefundLineItem('a', 1)),
        );
    }

    public function testEachDiscountLineAbsorbsOneCent(): void
    {
        $lines = [self::line('a', 2, 80.00), self::discount('coupon', -8.00), self::discount('voucher', -4.00)];

        $this->assertSame(
            [33.98, [['a', 1.0, 0.0], ['coupon', 0.0, -4.01], ['voucher', 0.0, -2.01]]],
            $this->calculate($lines, new RefundLineItem('a', 1, 33.98)),
        );
    }

    /**
     * @param list<array{string, float, float}> $reductions
     */
    #[DataProvider('lineProvider')]
    public function testOneLine(
        string $currency,
        float $quantity,
        float $lineAmount,
        float $returnedQuantity,
        ?float $amount,
        float $expectedAmount,
        array $reductions,
    ): void {
        $this->assertSame(
            [$expectedAmount, $reductions],
            $this->calculateIn($currency, [self::line('a', $quantity, $lineAmount)], new RefundLineItem('a', $returnedQuantity, $amount)),
        );
    }

    public function testRefundingOneUnitAtATimeAddsUpToWhatWasPaid(): void
    {
        $unitsLeft = 3;
        $productLeft = 10.00;
        $discountLeft = -1.00;
        $refunded = [];
        while ($unitsLeft > 0) {
            $lines = [self::line('a', $unitsLeft, $productLeft), self::discount('coupon', $discountLeft)];
            [$amount] = $this->calculate($lines, new RefundLineItem('a', 1));
            $refunded[] = $amount;

            // The API prices the lines again after each refund.
            $unit = round($productLeft / $unitsLeft, 2);
            $productLeft = round($productLeft - $unit, 2);
            $discountLeft = round($discountLeft + $unit - $amount, 2);
            $unitsLeft--;
        }

        $this->assertSame(9.00, round(array_sum($refunded), 2));
        $this->assertEquals([0.0, 0.0], [$productLeft, $discountLeft]);
    }

    public function testShippingTakesNoShareOfTheDiscount(): void
    {
        $lines = [
            self::line('a', 1, 10.00),
            self::line('shipping', 1, 5.00, null, LineItem::TYPE_SHIPPING),
            self::discount('coupon', -1.00),
        ];

        $this->assertSame([5.00, [['shipping', 1.0, 0.0]]], $this->calculate($lines, new RefundLineItem('shipping', 1)));
    }

    public function testTheCustomerGetsExactlyTheAmountWhateverTheDiscount(): void
    {
        $lines = [self::line('a', 2, 40.00), self::line('b', 1, 60.00), self::discount('coupon', -10.00)];

        // The full price of the unit, an amount that is neither price, and money only.
        $this->assertSame([20.00, [['a', 1.0, 0.0]]], $this->calculate($lines, new RefundLineItem('a', 1, 20.00)));
        $this->assertSame([19.00, [['a', 0.0, 9.5]]], $this->calculate($lines, new RefundLineItem('a', 1, 19.00)));
        $this->assertSame([5.00, [['a', 0.0, 2.5]]], $this->calculate($lines, new RefundLineItem('a', amount: 5.00)));
    }

    /**
     * @param list<array{string, float, float}> $reductions
     */
    #[DataProvider('roundingDifferenceProvider')]
    public function testTheDiscountAbsorbsARoundingDifference(float $amount, array $reductions): void
    {
        // PluginCore's price for a unit is 36.00: 40.00 less 4.00 of the coupon.
        $lines = [self::line('a', 2, 80.00), self::discount('coupon', -8.00)];

        $this->assertSame([$amount, $reductions], $this->calculate($lines, new RefundLineItem('a', 1, $amount)));
    }

    public function testTheRoundingUnitIsTheOneOfTheCurrency(): void
    {
        $lines = [self::line('a', 2, 8000), self::discount('coupon', -800)];

        $this->assertSame(
            [3599.0, [['a', 1.0, 0.0], ['coupon', 0.0, -401.0]]],
            $this->calculateIn('JPY', $lines, new RefundLineItem('a', 1, 3599)),
        );
    }

    public function testTheSharesOfAllProductsAddUpToTheDiscount(): void
    {
        $lines = [self::line('a', 1, 10.00), self::line('b', 1, 10.00), self::line('c', 1, 10.00), self::discount('coupon', -10.00)];

        // 3.33 + 3.34 + 3.33: the whole discount line is taken off.
        $this->assertSame(
            [20.00, [['a', 1.0, 0.0], ['b', 1.0, 0.0], ['c', 1.0, 0.0], ['coupon', 1.0, 0.0]]],
            $this->calculate($lines, new RefundLineItem('a', 1), new RefundLineItem('b', 1), new RefundLineItem('c', 1)),
        );
    }
}
