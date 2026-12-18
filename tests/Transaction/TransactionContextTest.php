<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Transaction;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\Transaction\Transaction;

class TransactionContextTest extends TestCase
{
    public function testAutoConfirmationIsOffByDefault(): void
    {
        $this->assertFalse((new TransactionContext())->autoConfirmationEnabled);
    }

    public function testToString(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->merchantReference = 'ORDER-123';
        $context->customerId = 'CUST-001';
        $context->currencyCode = new CurrencyCode('EUR');
        $context->language = 'en-US';
        $context->successUrl = new Url('http://localhost/success');
        $context->failedUrl = new Url('http://localhost/failed');
        $context->expectedGrandTotal = 100.00;

        $billing = new Address();
        $billing->city = 'Test City';
        $billing->country = 'DE';
        $context->billingAddress = $billing;

        $json = (string) $context;
        $this->assertJson($json);
        $decoded = json_decode($json, true);

        $this->assertEquals(1, $decoded['spaceId']);
        $this->assertEquals('ORDER-123', $decoded['merchantReference']);
        $this->assertEquals('CUST-001', $decoded['customerId']);
        $this->assertEquals('EUR', $decoded['currencyCode']);
        $this->assertArrayHasKey('billingAddress', $decoded);
    }

    public function testNewFieldsDefaultToEmptyValues(): void
    {
        $context = new TransactionContext();

        $this->assertNull($context->invoiceMerchantReference);
        $this->assertSame([], $context->metaData);
        $this->assertSame([], $context->allowedPaymentMethodConfigurations);
    }

    public function testFromTransactionCarriesCustomerIdOver(): void
    {
        $transaction = new Transaction();
        $transaction->spaceId = 123;
        $transaction->currency = new CurrencyCode('CHF');
        $transaction->billingAddress = new Address();
        $transaction->customerId = 'CUST-001';

        $context = TransactionContext::fromTransaction($transaction);

        $this->assertSame('CUST-001', $context->customerId);
    }

    public function testFromTransactionCopiesTheLanguage(): void
    {
        $transaction = new Transaction();
        $transaction->spaceId = 123;
        $transaction->currency = new CurrencyCode('CHF');
        $transaction->billingAddress = new Address();
        $transaction->language = 'de-CH';

        $context = TransactionContext::fromTransaction($transaction);

        $this->assertSame('de-CH', $context->language);
    }

    public function testFromTransactionFallsBackToEnglishWithoutALanguage(): void
    {
        $transaction = new Transaction();
        $transaction->spaceId = 123;
        $transaction->currency = new CurrencyCode('CHF');
        $transaction->billingAddress = new Address();

        $context = TransactionContext::fromTransaction($transaction);

        $this->assertSame('en-US', $context->language);
    }

    /**
     * A guest transaction stays without a customer: neither the billing email
     * nor a shared 'guest' placeholder stands in for the missing customer ID.
     */
    public function testFromTransactionKeepsMissingCustomerIdNull(): void
    {
        $transaction = new Transaction();
        $transaction->spaceId = 123;
        $transaction->currency = new CurrencyCode('CHF');
        $transaction->billingAddress = new Address();
        $transaction->billingPersonalDetails = new PersonalDetails(emailAddress: 'guest@example.com');

        $context = TransactionContext::fromTransaction($transaction);

        $this->assertNull($context->customerId);
    }

    /**
     * A recurring transaction belongs to the same order, so it keeps the meta data
     * the shop stored on the original.
     */
    public function testFromTransactionCopiesMetaData(): void
    {
        $transaction = new Transaction();
        $transaction->spaceId = 123;
        $transaction->currency = new CurrencyCode('CHF');
        $transaction->billingAddress = new Address();
        $transaction->shippingAddress = new Address();
        $transaction->metaData = ['shopPaymentMethodId' => '6001'];

        $context = TransactionContext::fromTransaction($transaction);

        $this->assertSame(['shopPaymentMethodId' => '6001'], $context->metaData);
    }

    public function testNewFieldsCanBeSet(): void
    {
        $context = new TransactionContext();
        $context->invoiceMerchantReference = 'INV-001';
        $context->metaData = ['source' => 'checkout'];
        $context->allowedPaymentMethodConfigurations = [1, 2, 3];

        $this->assertSame('INV-001', $context->invoiceMerchantReference);
        $this->assertSame(['source' => 'checkout'], $context->metaData);
        $this->assertSame([1, 2, 3], $context->allowedPaymentMethodConfigurations);
    }

    public function testSanitizeTruncatesShippingMethod(): void
    {
        $context = new TransactionContext();
        $context->shippingMethod = str_repeat('a', 250);

        $context->sanitize();

        $this->assertSame(str_repeat('a', 200), $context->shippingMethod);
    }

    public function testSanitizeLeavesShortShippingMethodUntouched(): void
    {
        $context = new TransactionContext();
        $context->shippingMethod = 'Standard Shipping';

        $context->sanitize();

        $this->assertSame('Standard Shipping', $context->shippingMethod);
    }

    public function testSanitizeLeavesNullShippingMethodAsNull(): void
    {
        $context = new TransactionContext();

        $context->sanitize();

        $this->assertNull($context->shippingMethod);
    }

    /**
     * fromTransaction() must carry the billing and shipping identities over
     * unchanged, so a follow-up transaction keeps the shipping recipient.
     */
    public function testFromTransactionCopiesBillingAndShippingIdentities(): void
    {
        $billingPersonal = new PersonalDetails(emailAddress: 'billing@example.com', familyName: 'Biller');
        $billingCompany = new CompanyDetails(organizationName: 'Billing Co');
        $shippingPersonal = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');
        $shippingCompany = new CompanyDetails(organizationName: 'Shipping Co');

        $transaction = new Transaction();
        $transaction->spaceId = 123;
        $transaction->currency = new CurrencyCode('CHF');
        $transaction->billingAddress = new Address();
        $transaction->shippingAddress = new Address();
        $transaction->billingPersonalDetails = $billingPersonal;
        $transaction->billingCompanyDetails = $billingCompany;
        $transaction->shippingPersonalDetails = $shippingPersonal;
        $transaction->shippingCompanyDetails = $shippingCompany;

        $context = TransactionContext::fromTransaction($transaction);

        $this->assertSame($billingPersonal, $context->billingPersonalDetails);
        $this->assertSame($billingCompany, $context->billingCompanyDetails);
        $this->assertSame($shippingPersonal, $context->shippingPersonalDetails);
        $this->assertSame($shippingCompany, $context->shippingCompanyDetails);
    }

    public function testFromTransactionRejectsATransactionWithoutACurrency(): void
    {
        $transaction = new Transaction();
        $transaction->id = 456;
        $transaction->spaceId = 123;

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('Transaction 456 reports no currency.');

        TransactionContext::fromTransaction($transaction);
    }

    public function testSanitizeRemovesInvisibleCharactersFromShippingMethod(): void
    {
        $context = new TransactionContext();
        $context->shippingMethod = "Standard\u{200B} Shipping";

        $context->sanitize();

        $this->assertSame('Standard Shipping', $context->shippingMethod);
    }
}
