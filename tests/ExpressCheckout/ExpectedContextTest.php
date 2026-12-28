<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;

class ExpectedContextTest extends TestCase
{
    public function testItCarriesWhatTheShopExpectsTheApprovedSessionToCost(): void
    {
        $lineItems = new LineItemCollection(
            $this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT),
            $this->lineItem('shipping', 4.99, LineItem::TYPE_SHIPPING),
        );

        $expected = new ExpectedContext(new CurrencyCode('EUR'), $lineItems, 24.99, 'standard');

        $this->assertSame('EUR', $expected->currencyCode->value);
        $this->assertSame($lineItems, $expected->lineItems);
        $this->assertSame(24.99, $expected->expectedGrandTotal);
        $this->assertSame('standard', $expected->selectedShippingOptionId);
    }

    public function testTheSelectedShippingOptionIsOptionalForCartsThatNeedNoShipping(): void
    {
        $expected = new ExpectedContext(new CurrencyCode('EUR'), new LineItemCollection(), 20.0);

        $this->assertNull($expected->selectedShippingOptionId);
    }

    public function testFindShippingLineReturnsTheRebuiltShippingLine(): void
    {
        $shippingLine = $this->lineItem('shipping', 4.99, LineItem::TYPE_SHIPPING);
        $expected = new ExpectedContext(
            new CurrencyCode('EUR'),
            new LineItemCollection($this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT), $shippingLine),
            24.99,
            'standard',
        );

        $this->assertSame($shippingLine, $expected->findShippingLine());
    }

    /**
     * The shipping-line trap: the wallet adds a shipping line the original cart never had, so an
     * expectation rebuilt from the cart the session was created with has none. Reconciliation
     * relies on being able to see that, so it can report the omission rather than an unexplained
     * amount difference.
     */
    public function testFindShippingLineReturnsNullWhenTheRebuiltCartOmittedIt(): void
    {
        $expected = new ExpectedContext(
            new CurrencyCode('EUR'),
            new LineItemCollection($this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT)),
            24.99,
            'standard',
        );

        $this->assertNull($expected->findShippingLine());
    }

    public function testFindShippingLineIgnoresOtherLineItemTypes(): void
    {
        $expected = new ExpectedContext(
            new CurrencyCode('EUR'),
            new LineItemCollection(
                $this->lineItem('discount', -5.0, LineItem::TYPE_DISCOUNT),
                $this->lineItem('fee', 1.0, LineItem::TYPE_FEE),
            ),
            16.0,
        );

        $this->assertNull($expected->findShippingLine());
    }

    public function testFindShippingLineReturnsTheFirstOfSeveralShippingLines(): void
    {
        $first = $this->lineItem('shipping-1', 4.99, LineItem::TYPE_SHIPPING);
        $expected = new ExpectedContext(
            new CurrencyCode('EUR'),
            new LineItemCollection($first, $this->lineItem('shipping-2', 9.99, LineItem::TYPE_SHIPPING)),
            34.97,
            'standard',
        );

        $this->assertSame($first, $expected->findShippingLine());
    }

    public function testItStringifiesAsJsonForLogging(): void
    {
        $expected = new ExpectedContext(new CurrencyCode('EUR'), new LineItemCollection(), 24.99, 'standard');

        $decoded = json_decode((string) $expected, true);

        $this->assertIsArray($decoded);
        $this->assertSame('EUR', $decoded['currencyCode']);
        $this->assertSame(24.99, $decoded['expectedGrandTotal']);
        $this->assertSame('standard', $decoded['selectedShippingOptionId']);
    }

    private function lineItem(string $sku, float $amountIncludingTax, string $type): LineItem
    {
        $lineItem = new LineItem();
        $lineItem->uniqueId = $sku;
        $lineItem->sku = $sku;
        $lineItem->name = $sku;
        $lineItem->quantity = 1.0;
        $lineItem->amountIncludingTax = $amountIncludingTax;
        $lineItem->unitPriceIncludingTax = $amountIncludingTax;
        $lineItem->type = $type;

        return $lineItem;
    }
}
