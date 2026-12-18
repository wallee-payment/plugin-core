<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Customer;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Customer\PersonalDetails;

class PersonalDetailsTest extends TestCase
{
    public function testLeavesShortValuesUntouched(): void
    {
        $details = new PersonalDetails(
            familyName: 'Doe',
            givenName: 'John',
            salutation: 'Mr',
        );

        $this->assertSame('Doe', $details->familyName);
        $this->assertSame('John', $details->givenName);
        $this->assertSame('Mr', $details->salutation);
    }

    public function testTruncatesFamilyNameTo100Characters(): void
    {
        $details = new PersonalDetails(familyName: str_repeat('a', 150));

        $this->assertSame(str_repeat('a', 100), $details->familyName);
    }

    public function testTruncatesGivenNameTo100Characters(): void
    {
        $details = new PersonalDetails(givenName: str_repeat('b', 150));

        $this->assertSame(str_repeat('b', 100), $details->givenName);
    }

    public function testTruncatesSalutationTo20Characters(): void
    {
        $details = new PersonalDetails(salutation: str_repeat('c', 30));

        $this->assertSame(str_repeat('c', 20), $details->salutation);
    }

    public function testNullValuesRemainNull(): void
    {
        $details = new PersonalDetails();

        $this->assertNull($details->familyName);
        $this->assertNull($details->givenName);
        $this->assertNull($details->salutation);
    }

    public function testDoesNotTruncateTheEmailAddress(): void
    {
        $email = str_repeat('a', 300) . '@example.com';

        $this->assertSame($email, (new PersonalDetails(emailAddress: $email))->emailAddress);
    }

    public function testRemovesInvisibleCharactersFromEveryField(): void
    {
        $details = new PersonalDetails(
            emailAddress: "\u{200B}jane@example.com\n",
            familyName: "Do\u{AD}e",
            givenName: "Ja\x00ne",
            mobilePhoneNumber: "\u{202A}+41790000000\u{202C}",
            salutation: "Mr\u{200B}s",
            socialSecurityNumber: "\u{FEFF}756",
        );

        $this->assertSame('jane@example.com', $details->emailAddress);
        $this->assertSame('Doe', $details->familyName);
        $this->assertSame('Jane', $details->givenName);
        $this->assertSame('+41790000000', $details->mobilePhoneNumber);
        $this->assertSame('Mrs', $details->salutation);
        $this->assertSame('756', $details->socialSecurityNumber);
    }

    public function testTruncatesMobilePhoneAndSocialSecurityNumberTo100Characters(): void
    {
        $details = new PersonalDetails(
            mobilePhoneNumber: str_repeat('1', 150),
            socialSecurityNumber: str_repeat('2', 150),
        );

        $this->assertSame(str_repeat('1', 100), $details->mobilePhoneNumber);
        $this->assertSame(str_repeat('2', 100), $details->socialSecurityNumber);
    }
}
