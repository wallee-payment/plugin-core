<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\LineItem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;

/**
 * LineItemCollection::roundedTo() rounds every amount and discount to the currency's precision,
 * since the API rejects an amount with more decimals than the currency has.
 */
class LineItemCollectionRoundedToTest extends TestCase
{
    /**
     * @return array<string, array{string, float, float}>
     */
    public static function amounts(): array
    {
        return [
            'two decimals, half up' => ['CHF', 10.005, 10.01],
            'two decimals, down' => ['EUR', 19.994, 19.99],
            'already rounded' => ['EUR', 4.5, 4.5],
            'no minor unit' => ['JPY', 1500.4, 1500.0],
            'no minor unit, half up' => ['JPY', 299.5, 300.0],
            'three decimals' => ['KWD', 1.2345, 1.235],
            'negative discount line' => ['EUR', -5.005, -5.01],
        ];
    }

    #[DataProvider('amounts')]
    public function testItRoundsEachAmountToTheCurrency(string $currency, float $amount, float $expected): void
    {
        $rounded = (new LineItemCollection($this->lineItem($amount)))->roundedTo(new CurrencyCode($currency));

        $this->assertSame($expected, $rounded->first()?->amountIncludingTax);
    }

    public function testItRoundsTheDiscount(): void
    {
        $item = $this->lineItem(17.995);
        $item->discountIncludingTax = 2.005;

        $rounded = (new LineItemCollection($item))->roundedTo(new CurrencyCode('CHF'))->first();

        $this->assertNotNull($rounded);
        $this->assertSame(2.01, $rounded->discountIncludingTax);
    }

    public function testALineWithoutADiscountKeepsNone(): void
    {
        $rounded = (new LineItemCollection($this->lineItem(9.999)))->roundedTo(new CurrencyCode('EUR'))->first();

        $this->assertNotNull($rounded);
        $this->assertNull($rounded->discountIncludingTax);
    }

    /**
     * The shop's own line items keep the amounts it set; the result holds copies, in the same
     * order.
     */
    public function testItRoundsCopiesAndKeepsTheOrder(): void
    {
        $first = $this->lineItem(10.005, 'first');
        $second = $this->lineItem(1.111, 'second');

        $rounded = (new LineItemCollection($first, $second))->roundedTo(new CurrencyCode('EUR'))->all();

        $this->assertSame(10.005, $first->amountIncludingTax);
        $this->assertSame(1.111, $second->amountIncludingTax);
        $this->assertNotSame($first, $rounded[0]);
        $this->assertSame(['first', 'second'], [$rounded[0]->uniqueId, $rounded[1]->uniqueId]);
    }

    private function lineItem(float $amountIncludingTax, string $uniqueId = 'item'): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = $uniqueId;
        $item->sku = $uniqueId;
        $item->name = $uniqueId;
        $item->quantity = 1.0;
        $item->amountIncludingTax = $amountIncludingTax;

        return $item;
    }
}
