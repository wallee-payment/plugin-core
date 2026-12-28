<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\Url;

class ExpressCheckoutContextTest extends TestCase
{
    public function testItStartsWithAnEmptyCart(): void
    {
        $context = new ExpressCheckoutContext();

        $this->assertTrue($context->lineItems->isEmpty());
    }

    public function testItCarriesTheCartTheSessionStartsFrom(): void
    {
        $context = new ExpressCheckoutContext();
        $context->spaceId = 7;
        $context->currencyCode = new CurrencyCode('EUR');
        $context->lineItems = new LineItemCollection($this->lineItem('sku-1', 20.0));

        $this->assertSame(7, $context->spaceId);
        $this->assertSame('EUR', $context->currencyCode->value);
        $this->assertCount(1, $context->lineItems);
    }

    /**
     * Both URLs are the shop's own routes without any identifier: session creation appends the
     * generated UUID, which does not exist when the shop plugin populates this object.
     */
    public function testItCarriesBaseUrlsWithoutASessionIdentifier(): void
    {
        $context = new ExpressCheckoutContext();
        $context->merchantRedirectBaseUrl = new Url('https://shop.example.com/express-checkout/return');
        $context->shippingCallbackBaseUrl = new Url('https://shop.example.com/express-checkout/shipping');

        $this->assertSame('https://shop.example.com/express-checkout/return', $context->merchantRedirectBaseUrl->value);
        $this->assertSame('https://shop.example.com/express-checkout/shipping', $context->shippingCallbackBaseUrl->value);
    }

    public function testItStringifiesAsJsonForLogging(): void
    {
        $context = new ExpressCheckoutContext();
        $context->spaceId = 7;
        $context->currencyCode = new CurrencyCode('EUR');
        $context->merchantRedirectBaseUrl = new Url('https://shop.example.com/express-checkout/return');
        $context->shippingCallbackBaseUrl = new Url('https://shop.example.com/express-checkout/shipping');

        $decoded = json_decode((string) $context, true);

        $this->assertIsArray($decoded);
        $this->assertSame(7, $decoded['spaceId']);
        $this->assertSame('EUR', $decoded['currencyCode']);
        $this->assertSame('https://shop.example.com/express-checkout/shipping', $decoded['shippingCallbackBaseUrl']);
        $this->assertSame([], $decoded['lineItems']);
    }

    private function lineItem(string $sku, float $amountIncludingTax): LineItem
    {
        $lineItem = new LineItem();
        $lineItem->uniqueId = $sku;
        $lineItem->sku = $sku;
        $lineItem->name = $sku;
        $lineItem->quantity = 1.0;
        $lineItem->amountIncludingTax = $amountIncludingTax;
        $lineItem->unitPriceIncludingTax = $amountIncludingTax;

        return $lineItem;
    }
}
