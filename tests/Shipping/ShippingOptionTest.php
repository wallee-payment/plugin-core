<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Tax\Tax;

class ShippingOptionTest extends TestCase
{
    public function testItCarriesEverythingTheWalletSheetNeeds(): void
    {
        $vat = new Tax('VAT', 19.0);

        $option = new ShippingOption(
            id: 'dhl_express',
            label: 'Express, next day',
            amountIncludingTax: 12.5,
            currencyCode: new CurrencyCode('EUR'),
            description: 'Delivered before 12:00 on the next working day',
            taxes: [$vat],
            selected: true,
        );

        $this->assertSame('dhl_express', $option->id);
        $this->assertSame('Express, next day', $option->label);
        $this->assertSame(12.5, $option->amountIncludingTax);
        $this->assertSame('EUR', $option->currencyCode->value);
        $this->assertSame('Delivered before 12:00 on the next working day', $option->description);
        $this->assertSame([$vat], $option->taxes);
        $this->assertTrue($option->selected);
    }

    public function testDescriptionTaxesAndSelectionAreOptional(): void
    {
        $option = new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'));

        $this->assertNull($option->description);
        $this->assertSame([], $option->taxes);
        $this->assertFalse($option->selected);
    }

    public function testItRefusesTaxesThatAreNotTaxObjects(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // @phpstan-ignore-next-line Intentionally passing a rate where a Tax is required.
        new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'), taxes: [19.0]);
    }

    public function testItSerializesToTheDocumentedShape(): void
    {
        $option = new ShippingOption(
            'standard',
            'Standard',
            9.99,
            new CurrencyCode('CHF'),
            'Delivery in 3-5 business days',
            [new Tax('VAT', 7.7)],
        );

        $this->assertSame(
            '{"id":"standard","label":"Standard","description":"Delivery in 3-5 business days",'
            . '"amountIncludingTax":9.99,"taxes":[{"title":"VAT","rate":7.7}],"currency":"CHF"}',
            json_encode($option),
        );
    }

    /**
     * The selection is read from an approved session; the callback response has no such field.
     */
    public function testItOmitsTheSelectionAndAMissingDescription(): void
    {
        $option = new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR'), selected: true);

        $this->assertSame(
            '{"id":"standard","label":"Standard","amountIncludingTax":4.99,"taxes":[],"currency":"EUR"}',
            json_encode($option),
        );
    }
}
