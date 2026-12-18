<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\LineItem;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Tax\Tax;

/**
 * LineItemCollection::spreadDiscount() splits a cart discount into one discount line per
 * set of taxes, in proportion to the line items' amounts, adding up to the discount exactly.
 */
class LineItemCollectionSpreadDiscountTest extends TestCase
{
    /**
     * @return list<array{name: string, amount: float, taxes: list<string>}>
     */
    private static function describe(LineItemCollection $lines): array
    {
        return array_map(static fn (LineItem $line): array => [
            'name' => $line->name,
            'amount' => $line->amountIncludingTax,
            'taxes' => array_map(static fn (Tax $tax): string => $tax->title . ' ' . $tax->rate, $line->getTaxes()),
        ], $lines->all());
    }
    /**
     * @param list<Tax> $taxes
     */
    private static function product(string $id, float $amount, array $taxes): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = $id;
        $item->name = $id;
        $item->quantity = 1;
        $item->amountIncludingTax = $amount;
        foreach ($taxes as $tax) {
            $item->addTax($tax);
        }

        return $item;
    }

    public function testADiscountIsSplitByTaxRate(): void
    {
        $cart = new LineItemCollection(
            self::product('book', 40.00, [new Tax('VAT', 2.6)]),
            self::product('tshirt', 60.00, [new Tax('VAT', 8.1)]),
        );

        $discount = $cart->spreadDiscount('coupon-SUMMER', 'Coupon SUMMER', 10.00, new CurrencyCode('CHF'));

        $this->assertSame([
            ['name' => 'Coupon SUMMER (2.6% tax)', 'amount' => -4.00, 'taxes' => ['VAT 2.6']],
            ['name' => 'Coupon SUMMER (8.1% tax)', 'amount' => -6.00, 'taxes' => ['VAT 8.1']],
        ], self::describe($discount));
        foreach ($discount as $line) {
            $this->assertSame(LineItem::TYPE_DISCOUNT, $line->type);
            $this->assertSame('coupon-SUMMER', $line->uniqueId);
            $this->assertSame($line->amountIncludingTax, $line->unitPriceIncludingTax);
            $this->assertFalse($line->shippingRequired);
        }
    }

    public function testANegativeDiscountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LineItemCollection(self::product('a', 10.00, [])))->spreadDiscount('c', 'C', -5.00, new CurrencyCode('CHF'));
    }

    public function testAPartAddingUpToZeroOrLessGetsNoShare(): void
    {
        $cart = new LineItemCollection(
            self::product('tshirt', 60.00, [new Tax('VAT', 8.1)]),
            self::product('book', 40.00, [new Tax('VAT', 2.6)]),
            self::product('earlier-coupon', -50.00, [new Tax('VAT', 3.8)]),
        );

        $this->assertSame([
            ['name' => 'Coupon (8.1% tax)', 'amount' => -6.00, 'taxes' => ['VAT 8.1']],
            ['name' => 'Coupon (2.6% tax)', 'amount' => -4.00, 'taxes' => ['VAT 2.6']],
        ], self::describe($cart->spreadDiscount('coupon', 'Coupon', 10.00, new CurrencyCode('CHF'))));
    }

    public function testCurrencyPrecisionIsUsed(): void
    {
        $cart = new LineItemCollection(
            self::product('a', 1000, [new Tax('VAT', 10)]),
            self::product('b', 2000, [new Tax('VAT', 8)]),
        );

        $amounts = array_map(static fn (LineItem $line): float => $line->amountIncludingTax, $cart->spreadDiscount('c', 'C', 100, new CurrencyCode('JPY'))->all());

        $this->assertSame([-33.0, -67.0], $amounts);
    }

    public function testLinesWithTheSameTaxesShareOnePart(): void
    {
        $cart = new LineItemCollection(
            self::product('a', 30.00, [new Tax('VAT', 8.1)]),
            self::product('b', 20.00, [new Tax('VAT', 8.1)]),
        );

        $this->assertSame(
            [['name' => 'Coupon', 'amount' => -5.00, 'taxes' => ['VAT 8.1']]],
            self::describe($cart->spreadDiscount('coupon', 'Coupon', 5.00, new CurrencyCode('CHF'))),
        );
    }

    public function testNothingToSpreadGivesNoLines(): void
    {
        $cart = new LineItemCollection(self::product('a', 10.00, [new Tax('VAT', 8.1)]));

        $this->assertCount(0, $cart->spreadDiscount('c', 'C', 0.0, new CurrencyCode('CHF')));
        $this->assertCount(0, (new LineItemCollection())->spreadDiscount('c', 'C', 5.00, new CurrencyCode('CHF')));
        $this->assertCount(0, (new LineItemCollection(self::product('free', 0.0, [])))->spreadDiscount('c', 'C', 5.00, new CurrencyCode('CHF')));
    }

    public function testTaxFreeLinesAndSeveralTaxesFormTheirOwnParts(): void
    {
        $cart = new LineItemCollection(
            self::product('voucher', 20.00, []),
            self::product('wine', 80.00, [new Tax('VAT', 8.1), new Tax('Alcohol', 2)]),
        );

        $this->assertSame([
            ['name' => 'Coupon (no tax)', 'amount' => -2.00, 'taxes' => []],
            ['name' => 'Coupon (8.1% + 2% tax)', 'amount' => -8.00, 'taxes' => ['VAT 8.1', 'Alcohol 2']],
        ], self::describe($cart->spreadDiscount('coupon', 'Coupon', 10.00, new CurrencyCode('CHF'))));
    }

    public function testTheLineItemsAreNotModified(): void
    {
        $book = self::product('book', 40.00, [new Tax('VAT', 2.6)]);

        (new LineItemCollection($book))->spreadDiscount('c', 'C', 10.00, new CurrencyCode('CHF'));

        $this->assertSame(40.00, $book->amountIncludingTax);
    }

    public function testTheOrderOfTaxesDoesNotSplitAPart(): void
    {
        $cart = new LineItemCollection(
            self::product('a', 50.00, [new Tax('VAT', 8.1), new Tax('Alcohol', 2)]),
            self::product('b', 50.00, [new Tax('Alcohol', 2), new Tax('VAT', 8.1)]),
        );

        $this->assertCount(1, $cart->spreadDiscount('coupon', 'Coupon', 10.00, new CurrencyCode('CHF')));
    }

    public function testTheRoundingDifferenceGoesToTheLargestPart(): void
    {
        $cart = new LineItemCollection(
            self::product('a', 10.00, [new Tax('VAT', 2.6)]),
            self::product('b', 10.00, [new Tax('VAT', 3.8)]),
            self::product('c', 10.00, [new Tax('VAT', 8.1)]),
            self::product('d', 10.00, [new Tax('VAT', 8.1)]),
        );

        $amounts = array_map(static fn (LineItem $line): float => $line->amountIncludingTax, $cart->spreadDiscount('c', 'C', 10.00, new CurrencyCode('CHF'))->all());

        $this->assertSame([-2.50, -2.50, -5.00], $amounts);

        $thirds = new LineItemCollection(
            self::product('a', 10.00, [new Tax('VAT', 2.6)]),
            self::product('b', 20.00, [new Tax('VAT', 8.1)]),
        );
        $amounts = array_map(static fn (LineItem $line): float => $line->amountIncludingTax, $thirds->spreadDiscount('c', 'C', 10.00, new CurrencyCode('CHF'))->all());

        $this->assertSame([-3.33, -6.67], $amounts);
    }
}
