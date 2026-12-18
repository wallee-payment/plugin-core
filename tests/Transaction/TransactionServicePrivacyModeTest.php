<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Transaction;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\State;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionGatewayInterface;
use Wallee\PluginCore\Transaction\TransactionPersistenceInterface;
use Wallee\PluginCore\Transaction\TransactionService;

/**
 * Privacy mode: until the order is placed, creates and updates carry each address's
 * country and no other personal data, and a stored transaction that holds personal data
 * is replaced by a new one instead of being updated.
 */
class TransactionServicePrivacyModeTest extends TestCase
{
    private MockObject&TransactionGatewayInterface $gateway;
    private MockObject&TransactionPersistenceInterface $persistence;

    private static function address(string $street, string $country): Address
    {
        $address = new Address();
        $address->street = $street;
        $address->city = 'Zurich';
        $address->postcode = '8000';
        $address->phoneNumber = '+41 44 000 00 00';
        $address->country = $country;

        return $address;
    }

    private static function context(?int $transactionId = null): TransactionContext
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = $transactionId;
        $context->merchantReference = 'ORDER-1';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 10.00;
        $item = new LineItem();
        $item->uniqueId = 'product';
        $item->amountIncludingTax = 10.00;
        $context->lineItems = new LineItemCollection($item);
        $context->billingAddress = self::address('Bahnhofstrasse 1', 'CH');
        $context->shippingAddress = self::address('Hauptstrasse 2', 'DE');
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'jane@example.com', familyName: 'Doe', givenName: 'Jane');
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Doe', givenName: 'John');
        $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Acme', salesTaxNumber: 'CHE-123');
        $context->shippingCompanyDetails = new CompanyDetails(organizationName: 'Acme');
        $context->customerId = '42';

        return $context;
    }

    private static function pending(int $id): Transaction
    {
        $transaction = new Transaction();
        $transaction->id = $id;
        $transaction->spaceId = 1;
        $transaction->version = 3;
        $transaction->state = State::PENDING;

        return $transaction;
    }

    /**
     * A stored transaction as the gateway reads it back after a privacy-mode create:
     * country-only addresses, and details objects whose fields are all empty.
     */
    private static function pendingWithoutPersonalData(int $id): Transaction
    {
        $transaction = self::pending($id);
        $billing = new Address();
        $billing->country = 'CH';
        $transaction->billingAddress = $billing;
        $transaction->billingPersonalDetails = new PersonalDetails();
        $transaction->billingCompanyDetails = new CompanyDetails();

        return $transaction;
    }

    /**
     * @return iterable<string, array{\Closure(Transaction): void}>
     */
    public static function personalData(): iterable
    {
        yield 'customer ID' => [static function (Transaction $t): void {
            $t->customerId = '42';
        }];
        yield 'email address' => [static function (Transaction $t): void {
            $t->billingPersonalDetails = new PersonalDetails(emailAddress: 'jane@example.com');
        }];
        yield 'street' => [static function (Transaction $t): void {
            $t->billingAddress->street = 'Bahnhofstrasse 1';
        }];
        yield 'shipping name' => [static function (Transaction $t): void {
            $t->shippingPersonalDetails = new PersonalDetails(givenName: 'John');
        }];
        yield 'company name' => [static function (Transaction $t): void {
            $t->billingCompanyDetails = new CompanyDetails(organizationName: 'Acme');
        }];
    }

    private static function sentWithoutPersonalData(TransactionContext $sent): bool
    {
        return $sent->billingAddress->country === 'CH'
            && $sent->billingAddress->street === null
            && $sent->billingAddress->city === null
            && $sent->billingAddress->postcode === null
            && $sent->billingAddress->phoneNumber === null
            && $sent->shippingAddress?->country === 'DE'
            && $sent->shippingAddress->street === null
            && $sent->billingPersonalDetails === null
            && $sent->shippingPersonalDetails === null
            && $sent->billingCompanyDetails === null
            && $sent->shippingCompanyDetails === null
            && $sent->customerId === null;
    }

    private static function sentWithPersonalData(TransactionContext $sent): bool
    {
        return $sent->billingAddress->street === 'Bahnhofstrasse 1'
            && $sent->billingPersonalDetails?->emailAddress === 'jane@example.com'
            && $sent->billingCompanyDetails?->organizationName === 'Acme'
            && $sent->customerId === '42';
    }

    private function service(bool $privacyMode): TransactionService
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('isPrivacyModeEnabled')->willReturn($privacyMode);
        $consistency = $this->createMock(LineItemConsistencyService::class);
        $consistency->method('ensureConsistency')
            ->willReturnCallback(static fn (array $items): LineItemCollection => new LineItemCollection(...$items));

        return new TransactionService($this->gateway, $consistency, $settings, $this->createMock(LoggerInterface::class));
    }

    protected function setUp(): void
    {
        $this->gateway = $this->createMock(TransactionGatewayInterface::class);
        $this->persistence = $this->createMock(TransactionPersistenceInterface::class);
    }

    public function testACreateInPrivacyModeSendsOnlyTheCountries(): void
    {
        $context = self::context();
        $billing = $context->billingAddress;

        $this->gateway->expects($this->once())->method('create')
            ->with($this->callback(self::sentWithoutPersonalData(...)))
            ->willReturn(self::pending(7));

        $this->service(privacyMode: true)->createTransaction($context);

        $this->assertSame('Bahnhofstrasse 1', $billing->street, "The shop's own address is not modified.");
    }

    public function testACreateWithoutPrivacyModeSendsEverything(): void
    {
        $this->gateway->expects($this->once())->method('create')
            ->with($this->callback(self::sentWithPersonalData(...)))
            ->willReturn(self::pending(7));

        $this->service(privacyMode: false)->createTransaction(self::context());
    }

    /**
     * @param \Closure(Transaction): void $addPersonalData
     * @dataProvider personalData
     */
    public function testAnUpsertInPrivacyModeReplacesATransactionHoldingPersonalData(\Closure $addPersonalData): void
    {
        $stored = self::pendingWithoutPersonalData(7);
        $addPersonalData($stored);

        $this->gateway->method('find')->willReturn($stored);
        $this->gateway->expects($this->never())->method('update');
        $this->gateway->expects($this->once())->method('create')
            ->with($this->callback(self::sentWithoutPersonalData(...)))
            ->willReturn(self::pending(8));
        $this->persistence->expects($this->once())->method('persist')->with(8);

        $result = $this->service(privacyMode: true)->upsert(self::context(transactionId: 7), $this->persistence);

        $this->assertSame(8, $result->id);
    }

    public function testAnUpsertInPrivacyModeUpdatesATransactionWithoutPersonalData(): void
    {
        $this->gateway->method('find')->willReturn(self::pendingWithoutPersonalData(7));
        $this->gateway->expects($this->never())->method('create');
        $this->gateway->expects($this->once())->method('update')
            ->with($this->callback(static fn (Transaction $read): bool => $read->id === 7 && $read->version === 3), $this->callback(self::sentWithoutPersonalData(...)))
            ->willReturn(self::pending(7));
        $this->persistence->expects($this->never())->method('persist');

        $this->service(privacyMode: true)->upsert(self::context(transactionId: 7), $this->persistence);
    }

    public function testThePlacedOrderSendsEverythingInPrivacyMode(): void
    {
        $context = self::context(transactionId: 7);
        $context->orderPlaced = true;
        $stored = self::pendingWithoutPersonalData(7);
        $stored->customerId = 'stale';

        $this->gateway->method('find')->willReturn($stored);
        $this->gateway->expects($this->never())->method('create');
        $this->gateway->expects($this->once())->method('update')
            ->with($this->callback(static fn (Transaction $read): bool => $read->id === 7 && $read->version === 3), $this->callback(self::sentWithPersonalData(...)))
            ->willReturn(self::pending(7));

        $this->service(privacyMode: true)->upsert($context, $this->persistence);
    }

    public function testWithoutPrivacyModeATransactionHoldingPersonalDataIsUpdated(): void
    {
        $stored = self::pending(7);
        $stored->customerId = '42';

        $this->gateway->method('find')->willReturn($stored);
        $this->gateway->expects($this->never())->method('create');
        $this->gateway->expects($this->once())->method('update')->willReturn(self::pending(7));

        $this->service(privacyMode: false)->upsert(self::context(transactionId: 7), $this->persistence);
    }
}
