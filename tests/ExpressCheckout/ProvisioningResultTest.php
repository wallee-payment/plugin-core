<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\ProvisioningResult;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\Url;

class ProvisioningResultTest extends TestCase
{
    public function testItCarriesTheOrderReferenceAndTheRebuiltExpectation(): void
    {
        $expected = new ExpectedContext(new CurrencyCode('EUR'), new LineItemCollection(), 24.99, 'standard');

        $successUrl = new Url('https://shop.example.com/order/10000001/success');
        $failureUrl = new Url('https://shop.example.com/order/10000001/failure');

        $result = new ProvisioningResult('10000001', $expected, $successUrl, $failureUrl);

        $this->assertSame('10000001', $result->merchantReference);
        $this->assertSame($expected, $result->expectedContext);
        $this->assertSame($successUrl, $result->successUrl);
        $this->assertSame($failureUrl, $result->failureUrl);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blankReferenceProvider(): array
    {
        return [
            'empty string' => [''],
            'spaces only' => ['   '],
            'whitespace only' => ["\n\t"],
        ];
    }

    /**
     * A blank reference produces a transaction that nothing can be matched back to, and the
     * failure would only surface when a webhook arrives for an order that cannot be found.
     */
    #[DataProvider('blankReferenceProvider')]
    public function testItRejectsABlankMerchantReference(string $merchantReference): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Merchant reference must not be blank.');

        new ProvisioningResult(
            $merchantReference,
            new ExpectedContext(new CurrencyCode('EUR'), new LineItemCollection(), 24.99),
            self::successUrl(),
            self::failureUrl(),
        );
    }

    public function testItPreservesTheReferenceVerbatim(): void
    {
        $result = new ProvisioningResult(
            ' ORDER-2026-0042 ',
            new ExpectedContext(new CurrencyCode('EUR'), new LineItemCollection(), 1.0),
            self::successUrl(),
            self::failureUrl(),
        );

        $this->assertSame(' ORDER-2026-0042 ', $result->merchantReference);
    }

    private static function successUrl(): Url
    {
        return new Url('https://shop.example.com/success');
    }

    private static function failureUrl(): Url
    {
        return new Url('https://shop.example.com/failure');
    }
}
