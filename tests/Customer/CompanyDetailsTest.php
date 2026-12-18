<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Customer;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Customer\CompanyDetails;

class CompanyDetailsTest extends TestCase
{
    public function testLeavesShortOrganizationNameUntouched(): void
    {
        $details = new CompanyDetails(organizationName: 'Acme Corp');

        $this->assertSame('Acme Corp', $details->organizationName);
    }

    public function testTruncatesOrganizationNameTo100Characters(): void
    {
        $details = new CompanyDetails(organizationName: str_repeat('a', 150));

        $this->assertSame(str_repeat('a', 100), $details->organizationName);
    }

    public function testNullOrganizationNameRemainsNull(): void
    {
        $details = new CompanyDetails();

        $this->assertNull($details->organizationName);
    }

    public function testRemovesInvisibleCharactersFromEveryField(): void
    {
        $details = new CompanyDetails(
            commercialRegisterNumber: "CH\u{200B}-1",
            organizationName: "Ac\x00me",
            salesTaxNumber: "\u{FEFF}CHE-1",
        );

        $this->assertSame('CH-1', $details->commercialRegisterNumber);
        $this->assertSame('Acme', $details->organizationName);
        $this->assertSame('CHE-1', $details->salesTaxNumber);
    }

    public function testTruncatesTheNumbersTo100Characters(): void
    {
        $details = new CompanyDetails(
            commercialRegisterNumber: str_repeat('1', 150),
            salesTaxNumber: str_repeat('2', 150),
        );

        $this->assertSame(str_repeat('1', 100), $details->commercialRegisterNumber);
        $this->assertSame(str_repeat('2', 100), $details->salesTaxNumber);
    }
}
