<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ErrorCode;
use Wallee\PluginCore\Shipping\ShippingError;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionsResult;

class ShippingOptionsResultTest extends TestCase
{
    public function testWithOptionsKeepsTheOfferedOptionsInOrder(): void
    {
        $standard = new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'));
        $express = new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'));

        $result = ShippingOptionsResult::withOptions($standard, $express);

        $this->assertFalse($result->isDeclined());
        $this->assertNull($result->error);
        $this->assertSame([$standard, $express], $result->shippingOptions->all());
    }

    public function testWithOptionsAcceptsExactlyOneSelectedOption(): void
    {
        $result = ShippingOptionsResult::withOptions(
            new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')),
            new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'), selected: true),
        );

        $this->assertSame('express', $result->shippingOptions->findSelected()?->id);
    }

    /**
     * An empty list tells the wallet "nothing to choose" without saying why, and costs the shop
     * the distinction between an undeliverable address and an outage.
     */
    public function testWithOptionsRejectsAnEmptyOfferInFavourOfAnExplicitDecline(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must offer at least one option');

        ShippingOptionsResult::withOptions();
    }

    public function testWithOptionsRejectsMoreThanOneSelectedOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('At most one shipping option may be flagged as selected.');

        ShippingOptionsResult::withOptions(
            new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'), selected: true),
            new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'), selected: true),
        );
    }

    public function testDeclinedCarriesTheErrorAndNoOptions(): void
    {
        $result = ShippingOptionsResult::declined(ErrorCode::COUNTRY_UNAVAILABLE, 'We do not ship to AU.');

        $this->assertTrue($result->isDeclined());
        $this->assertInstanceOf(ShippingError::class, $result->error);
        $this->assertSame(ErrorCode::COUNTRY_UNAVAILABLE, $result->error->code);
        $this->assertSame('We do not ship to AU.', $result->error->message);
        $this->assertTrue($result->shippingOptions->isEmpty());
    }

    public function testADeclineNeedsAMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ShippingOptionsResult::declined(ErrorCode::STORE_UNAVAILABLE, ' ');
    }

    public function testOfferedOptionsSerializeWithANullError(): void
    {
        $result = ShippingOptionsResult::withOptions(new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')));

        $this->assertSame(
            '{"shippingOptions":[{"id":"standard","label":"Standard","amountIncludingTax":4.99,"taxes":[],"currency":"EUR"}],"error":null}',
            json_encode($result),
        );
    }

    public function testADeclineSerializesWithAnEmptyOptionList(): void
    {
        $result = ShippingOptionsResult::declined(ErrorCode::SHIPPING_METHOD_UNAVAILABLE, 'No delivery method is available.');

        $this->assertSame(
            '{"shippingOptions":[],"error":{"error":"SHIPPING_METHOD_UNAVAILABLE","message":"No delivery method is available."}}',
            json_encode($result),
        );
    }

    /**
     * The callback response is relayed into a wallet sheet on the customer's device, so the result
     * type must be structurally incapable of carrying order, customer or cart data.
     */
    public function testItCannotCarryOrderOrCustomerData(): void
    {
        $properties = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new \ReflectionClass(ShippingOptionsResult::class))->getProperties(),
        );

        $this->assertSame(['shippingOptions', 'error'], $properties);
    }

    public function testTheOutcomeIsAlwaysExactlyOneOfTheTwoFactories(): void
    {
        $constructor = (new \ReflectionClass(ShippingOptionsResult::class))->getConstructor();

        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }
}
