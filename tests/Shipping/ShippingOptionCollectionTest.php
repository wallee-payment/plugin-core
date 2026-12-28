<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;

class ShippingOptionCollectionTest extends TestCase
{
    public function testItIsIterableCountableAndSerializable(): void
    {
        $standard = new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'));
        $express = new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'));

        $collection = new ShippingOptionCollection($standard, $express);

        $this->assertCount(2, $collection);
        $this->assertFalse($collection->isEmpty());
        $this->assertSame([$standard, $express], $collection->all());
        $this->assertSame([$standard, $express], iterator_to_array($collection));
        $this->assertSame([$standard, $express], $collection->jsonSerialize());
    }

    public function testAnEmptyCollectionReportsItself(): void
    {
        $collection = new ShippingOptionCollection();

        $this->assertTrue($collection->isEmpty());
        $this->assertCount(0, $collection);
        $this->assertNull($collection->findById('standard'));
        $this->assertNull($collection->findSelected());
    }

    public function testFindByIdReturnsTheMatchingOption(): void
    {
        $express = new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'));
        $collection = new ShippingOptionCollection(new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')), $express);

        $this->assertSame($express, $collection->findById('express'));
    }

    public function testFindByIdReturnsNullForAnUnknownIdentifier(): void
    {
        $collection = new ShippingOptionCollection(new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')));

        $this->assertNull($collection->findById('overnight'));
    }

    /**
     * Option identifiers are opaque shop-defined strings, so two that differ only in case may be
     * two genuinely different methods.
     */
    public function testFindByIdMatchesExactlyRatherThanCaseInsensitively(): void
    {
        $collection = new ShippingOptionCollection(new ShippingOption('DHL', 'DHL', 4.99, new CurrencyCode('EUR')));

        $this->assertNull($collection->findById('dhl'));
    }

    public function testFindSelectedReturnsTheCustomersChoice(): void
    {
        $selected = new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'), selected: true);
        $collection = new ShippingOptionCollection(new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')), $selected);

        $this->assertSame($selected, $collection->findSelected());
    }

    public function testFindSelectedReturnsNullWhenNothingHasBeenChosenYet(): void
    {
        $collection = new ShippingOptionCollection(
            new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')),
            new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR')),
        );

        $this->assertNull($collection->findSelected());
    }

    public function testFindSelectedReturnsTheFirstMatchWhenMoreThanOneIsFlagged(): void
    {
        $first = new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'), selected: true);
        $collection = new ShippingOptionCollection(
            $first,
            new ShippingOption('express', 'Express', 12.5, new CurrencyCode('EUR'), selected: true),
        );

        $this->assertSame($first, $collection->findSelected());
    }
}
