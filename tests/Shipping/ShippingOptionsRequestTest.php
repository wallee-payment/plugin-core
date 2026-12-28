<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;

class ShippingOptionsRequestTest extends TestCase
{
    private const REFERENCE = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

    public function testItCarriesTheReferenceTheCurrencyTheLanguageAndTheAddresses(): void
    {
        $shippingAddress = new Address();
        $shippingAddress->country = 'DE';
        $billingAddress = new Address();
        $billingAddress->country = 'AT';

        $request = new ShippingOptionsRequest(self::REFERENCE, new CurrencyCode('EUR'), 'de', $shippingAddress, $billingAddress);

        $this->assertSame(self::REFERENCE, $request->checkoutReference);
        $this->assertSame('EUR', $request->currencyCode->value);
        $this->assertSame('de', $request->language);
        $this->assertSame($shippingAddress, $request->shippingAddress);
        $this->assertSame($billingAddress, $request->billingAddress);
    }

    public function testTheLanguageAndTheAddressesAreOptional(): void
    {
        $request = new ShippingOptionsRequest(self::REFERENCE, new CurrencyCode('EUR'));

        $this->assertNull($request->language);
        $this->assertNull($request->shippingAddress);
        $this->assertNull($request->billingAddress);
    }

    public function testItAcceptsAPartialShippingAddress(): void
    {
        $address = new Address();
        $address->country = 'DE';
        $address->postcode = '10115';

        $request = new ShippingOptionsRequest(
            self::REFERENCE,
            new CurrencyCode('EUR'),
            shippingAddress: $address,
        );

        $this->assertNotNull($request->shippingAddress);
        $this->assertSame('DE', $request->shippingAddress->country);
        $this->assertSame('10115', $request->shippingAddress->postcode);
        $this->assertNull($request->shippingAddress->street);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyReferences(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
    }

    #[DataProvider('emptyReferences')]
    public function testItRejectsAnEmptyCheckoutReference(string $reference): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ShippingOptionsRequest($reference, new CurrencyCode('EUR'));
    }
}
