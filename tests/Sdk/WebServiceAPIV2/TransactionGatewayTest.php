<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\IntegrationMode as IntegrationModeEnum;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Transaction\CustomersPresence;
use Wallee\PluginCore\Transaction\LineItemVersion\State as LineItemVersionState;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionEnvironment;
use Wallee\PluginCore\Transaction\TransactionPaymentMethod;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\Address as SdkAddress;
use Wallee\Sdk\Model\CreationEntityState as SdkCreationEntityState;
use Wallee\Sdk\Model\CustomersPresence as SdkCustomersPresence;
use Wallee\Sdk\Model\FailureReason as SdkFailureReason;
use Wallee\Sdk\Model\LineItem as SdkLineItemResponse;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\PaymentConnector as SdkPaymentConnector;
use Wallee\Sdk\Model\PaymentConnectorConfiguration as SdkPaymentConnectorConfiguration;
use Wallee\Sdk\Model\PaymentMethodConfiguration as SdkPaymentMethodConfiguration;
use Wallee\Sdk\Model\PaymentMethodConfigurationListResponse;
use Wallee\Sdk\Model\Transaction as SdkTransaction;
use Wallee\Sdk\Model\TransactionCreate as SdkTransactionCreate;
use Wallee\Sdk\Model\TransactionLineItemVersion as SdkTransactionLineItemVersion;
use Wallee\Sdk\Model\TransactionLineItemVersionCreate as SdkTransactionLineItemVersionCreate;
use Wallee\Sdk\Model\TransactionLineItemVersionState as SdkTransactionLineItemVersionState;
use Wallee\Sdk\Model\TransactionState as SdkTransactionState;
use Wallee\Sdk\Service\TransactionLineItemVersionsService as SdkTransactionLineItemVersionsService;
use Wallee\Sdk\Service\TransactionsService as SdkTransactionsService;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;

class TransactionGatewayTest extends TestCase
{
    private TransactionGateway $gateway;
    private const EXPECTED_EXPAND = [
        'billingAddress',
        'lineItems',
        'paymentConnectorConfiguration.paymentMethodConfiguration',
        'shippingAddress',
        'token',
    ];

    private MockObject|LoggerInterface $logger;
    private MockObject|SdkProvider $sdkProvider;
    private MockObject|SdkTransactionLineItemVersionsService $sdkLineItemVersionsService;
    private MockObject|SdkTransactionsService $sdkTransactionsService;
    private MockObject|Settings $settings;

    /**
     * @return array<string, array{0: IntegrationModeEnum, 1: string}>
     */
    public static function integrationModeProvider(): array
    {
        return [
            'Payment Page' => [
                IntegrationModeEnum::PAYMENT_PAGE,
                'getPaymentTransactionsIdPaymentPageUrl',
            ],
            'Iframe' => [
                IntegrationModeEnum::IFRAME,
                'getPaymentTransactionsIdIframeJavascriptUrl',
            ],
            'Lightbox' => [
                IntegrationModeEnum::LIGHTBOX,
                'getPaymentTransactionsIdLightboxJavascriptUrl',
            ],
        ];
    }

    protected function setUp(): void
    {
        $this->sdkTransactionsService = $this->createMock(SdkTransactionsService::class);
        $this->sdkLineItemVersionsService = $this->createMock(SdkTransactionLineItemVersionsService::class);

        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->sdkProvider->method('getService')
            ->willReturnMap([
                [SdkTransactionLineItemVersionsService::class, $this->sdkLineItemVersionsService],
                [SdkTransactionsService::class, $this->sdkTransactionsService],
            ]);

        $this->logger = $this->createMock(LoggerInterface::class);
        $this->settings = $this->createMock(Settings::class);

        $this->gateway = new TransactionGateway(
            $this->sdkProvider,
            $this->logger,
            $this->settings,
        );
    }

    public function testCreateTransactionMapsLineItemType(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 123;
        $context->merchantReference = 'MAPPING-TEST';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->successUrl = new Url('http://success');
        $context->failedUrl = new Url('http://failed');
        $context->customerId = 'CUST-1';
        $context->billingAddress = new Address();
        $context->billingAddress->city = 'Winterthur';
        $context->billingAddress->country = 'CH';
        $context->billingAddress->phoneNumber = '+41791234567';
        $context->billingAddress->postcode = '8400';
        $context->billingAddress->street = 'Test Street 1';
        $context->billingPersonalDetails = new PersonalDetails(
            dateOfBirth: new \DateTimeImmutable('1990-01-01'),
            emailAddress: 'test@example.com',
            familyName: 'Tester',
            givenName: 'Tim',
            salutation: 'Mr',
        );
        $context->billingCompanyDetails = new CompanyDetails(
            organizationName: 'Test Org',
            salesTaxNumber: 'CHE-123.456.789',
        );

        $item = new LineItem();
        $item->uniqueId = 'SI-1';
        $item->sku = 'SKU-1';
        $item->name = 'Shipping Item';
        $item->quantity = 1.0;
        $item->amountIncludingTax = 10.00;
        $item->type = LineItem::TYPE_SHIPPING;

        $context->lineItems = new LineItemCollection($item);

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(777);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        // V2: postPaymentTransactions($space, $create)
        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $items = $create->getLineItems();
                    return count($items) === 1 && $items[0]->getType() === SdkLineItemType::SHIPPING;
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Verifies that a line item's discountIncludingTax is mapped onto the
     * SDK line item when set.
     */
    public function testCreateTransactionMapsDiscountIncludingTaxWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');

        $item = new LineItem();
        $item->uniqueId = 'SKU-1';
        $item->sku = 'SKU-1';
        $item->name = 'Discounted Product';
        $item->quantity = 1.0;
        $item->amountIncludingTax = 90.00;
        $item->discountIncludingTax = 10.00;

        $context->lineItems = new LineItemCollection($item);

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(778);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $items = $create->getLineItems();
                    return count($items) === 1 && $items[0]->getDiscountIncludingTax() === 10.00;
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Verifies that discountIncludingTax is omitted from the SDK line item
     * when not set, rather than being sent as an explicit null.
     */
    public function testCreateTransactionOmitsDiscountIncludingTaxWhenNull(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');

        $item = new LineItem();
        $item->uniqueId = 'SKU-1';
        $item->sku = 'SKU-1';
        $item->name = 'Regular Product';
        $item->quantity = 1.0;
        $item->amountIncludingTax = 100.00;

        $context->lineItems = new LineItemCollection($item);

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(779);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $items = $create->getLineItems();
                    return count($items) === 1 && $items[0]->getDiscountIncludingTax() === null;
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Verifies that customersPresence and deviceSessionIdentifier are
     * forwarded to the SDK transaction when the context provides them.
     */
    public function testCreateTransactionMapsCustomersPresenceAndDeviceSessionIdentifierWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');
        $context->customersPresence = CustomersPresence::VIRTUAL_PRESENT;
        $context->deviceSessionIdentifier = 'device-session-123';

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(780);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    return $create->getCustomersPresence() === SdkCustomersPresence::VIRTUAL_PRESENT
                        && $create->getDeviceSessionIdentifier() === 'device-session-123';
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Verifies that customersPresence and deviceSessionIdentifier are omitted
     * from the SDK transaction when the context leaves them unset, rather than
     * being sent as explicit nulls.
     */
    public function testCreateTransactionOmitsCustomersPresenceAndDeviceSessionIdentifierWhenNull(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(781);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    return $create->getCustomersPresence() === null
                        && $create->getDeviceSessionIdentifier() === null;
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * A context without personal details must still create a transaction:
     * customerEmailAddress is optional on the API, and the SDK setter rejects
     * an explicit null, so the field has to be omitted entirely.
     */
    public function testCreateTransactionOmitsCustomerEmailAddressWhenPersonalDetailsMissing(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = null;

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(782);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(
                    fn (SdkTransactionCreate $create) => $create->getCustomerEmailAddress() === null,
                ),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Personal details present but without an email address must behave the
     * same as no personal details at all.
     */
    public function testCreateTransactionOmitsCustomerEmailAddressWhenEmailMissing(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(givenName: 'Tim');

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(783);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(
                    fn (SdkTransactionCreate $create) => $create->getCustomerEmailAddress() === null,
                ),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * invoiceMerchantReference must reach the SDK transaction when the
     * context provides it: it was previously settable on TransactionContext
     * but never forwarded to the API.
     */
    public function testCreateTransactionMapsInvoiceMerchantReferenceWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->invoiceMerchantReference = 'INV-001';

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(789);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getInvoiceMerchantReference() === 'INV-001'),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Without an invoiceMerchantReference, the field must be omitted from
     * the SDK payload rather than sent as an explicit null.
     */
    public function testCreateTransactionOmitsInvoiceMerchantReferenceWhenNull(): void
    {
        $context = $this->buildMinimalContext();

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(790);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getInvoiceMerchantReference() === null),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * metaData and allowedPaymentMethodConfigurations must reach the SDK
     * transaction when the context provides them: both were previously
     * settable on TransactionContext but never forwarded to the API.
     */
    public function testCreateTransactionMapsMetaDataAndAllowedPaymentMethodConfigurationsWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->metaData = ['orderSource' => 'web'];
        $context->allowedPaymentMethodConfigurations = [111, 222];

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(784);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    return $create->getMetaData() === ['orderSource' => 'web']
                        && $create->getAllowedPaymentMethodConfigurations() === [111, 222];
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * With no metaData or allowedPaymentMethodConfigurations set, both fields
     * must be omitted from the SDK payload rather than sent as empty arrays.
     */
    public function testCreateTransactionSendsAutoConfirmationOnlyWhenEnabled(): void
    {
        $sent = [];
        $this->sdkTransactionsService->method('postPaymentTransactions')
            ->willReturnCallback(function (int $spaceId, SdkTransactionCreate $create) use (&$sent): SdkTransaction {
                $sent[] = $create->getAutoConfirmationEnabled();

                return $this->buildPendingSdkTransaction(785, 1);
            });

        $context = $this->buildMinimalContext();
        $this->gateway->create($context);
        $context->autoConfirmationEnabled = true;
        $this->gateway->create($context);

        $this->assertSame([false, true], $sent);
    }

    public function testCreateTransactionOmitsMetaDataAndAllowedPaymentMethodConfigurationsWhenEmpty(): void
    {
        $context = $this->buildMinimalContext();

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(785);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    return $create->getMetaData() === null
                        && $create->getAllowedPaymentMethodConfigurations() === null;
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    public function testFetchAvailablePaymentMethodsUsesSettingsMode(): void
    {
        $spaceId = 123;
        $transactionId = 999;

        // Mode 'iframe'
        $this->settings->method('getIntegrationMode')
            ->willReturn(IntegrationModeEnum::IFRAME);

        $sdkItem = new SdkPaymentMethodConfiguration();
        $sdkItem->setId(55);
        $sdkItem->setLinkedSpaceId($spaceId);
        $sdkItem->setResolvedTitle(['en-US' => 'Invoice']);
        $sdkItem->setState(SdkCreationEntityState::ACTIVE);

        // V2: getPaymentTransactionsIdPaymentMethodConfigurations
        $response = new PaymentMethodConfigurationListResponse();
        $response->setData([$sdkItem]);

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsIdPaymentMethodConfigurations')
            ->with($transactionId, 'iframe', $spaceId)
            ->willReturn($response);

        $results = $this->gateway->getAvailablePaymentMethods($spaceId, $transactionId, );

        $this->assertCount(1, $results, );
        $this->assertEquals(55, $results->first()->id, );
    }

    #[DataProvider('integrationModeProvider')]
    public function testFetchPaymentUrlDelegatesToCorrectMethod(
        IntegrationModeEnum $mode,
        string $methodName,
    ): void {
        $spaceId = 1;
        $txId = 2;
        $expectedUrl = 'https://wallee.com/pay';

        $this->settings->method('getIntegrationMode')->willReturn($mode);

        // Expect the method call on 'transactionsService' directly
        $this->sdkTransactionsService->expects($this->once())
            ->method($methodName)
            ->with($txId, $spaceId)
            ->willReturn($expectedUrl);

        $url = $this->gateway->getPaymentUrl($spaceId, $txId);

        $this->assertEquals($expectedUrl, $url);
    }

    public function testFindMapsDiagnosticsAndTimeline(): void
    {
        $spaceId = 123;
        $transactionId = 456;
        $now = new \DateTime();

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Insufficient funds']);
        $failureReason->setName(['en-US' => 'No Money']);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::FAILED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setLanguage('en-US');
        $sdkTransaction->setUserFailureMessage('Payment failed, please try again.');
        $sdkTransaction->setFailureReason($failureReason);

        $sdkTransaction->setCreatedOn($now);
        $sdkTransaction->setAuthorizedOn($now);
        $sdkTransaction->setProcessingOn($now);
        $sdkTransaction->setFailedOn($now);
        $sdkTransaction->setCompletedOn($now);

        // V2: getPaymentTransactionsId
        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertEquals('Insufficient funds', $transaction->failureReason->localize('en-US'));
        $this->assertEquals('Payment failed, please try again.', $transaction->userFailureMessage->localize('en-US'));
        $this->assertEquals($now->getTimestamp(), $transaction->createdOn->getTimestamp());
    }

    public function testFindMapsMetaData(): void
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(456);
        $sdkTransaction->setLinkedSpaceId(123);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setMetaData(['shopPaymentMethodId' => '6001', 'source' => 'checkout']);

        $this->sdkTransactionsService->method('getPaymentTransactionsId')->willReturn($sdkTransaction);

        $transaction = $this->gateway->find(123, 456);

        $this->assertSame(['shopPaymentMethodId' => '6001', 'source' => 'checkout'], $transaction->metaData);
    }

    public function testFindMapsMissingMetaDataToAnEmptyArray(): void
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(456);
        $sdkTransaction->setLinkedSpaceId(123);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);

        $this->sdkTransactionsService->method('getPaymentTransactionsId')->willReturn($sdkTransaction);

        $this->assertSame([], $this->gateway->find(123, 456)->metaData);
    }

    /**
     * Verifies that the environment and payment method snapshots are populated
     * from the SDK payload when it carries the full context.
     */
    public function testFindMapsEnvironmentAndPaymentMethodSnapshots(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkPaymentMethodConfiguration = new SdkPaymentMethodConfiguration();
        $sdkPaymentMethodConfiguration->setId(88);
        $sdkPaymentMethodConfiguration->setResolvedImageUrl('https://gateway.test/s/1/resource/payment/visa.svg');

        // Unlike WebServiceAPIV1, this SDK version models the connector as an object.
        $sdkConnector = new SdkPaymentConnector();
        $sdkConnector->setId(31);

        $sdkConnectorConfiguration = new SdkPaymentConnectorConfiguration();
        $sdkConnectorConfiguration->setPaymentMethodConfiguration($sdkPaymentMethodConfiguration);
        $sdkConnectorConfiguration->setConnector($sdkConnector);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setSpaceViewId(7);
        $sdkTransaction->setLanguage('de-CH');
        $sdkTransaction->setPaymentConnectorConfiguration($sdkConnectorConfiguration);

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionEnvironment::class, $transaction->environment);
        $this->assertSame(7, $transaction->environment->spaceViewId);
        $this->assertSame('de-CH', $transaction->environment->language);

        $this->assertInstanceOf(TransactionPaymentMethod::class, $transaction->paymentMethod);
        $this->assertSame(88, $transaction->paymentMethod->paymentMethodId);
        $this->assertSame(31, $transaction->paymentMethod->connectorId);
        $this->assertSame(
            'https://gateway.test/s/1/resource/payment/visa.svg',
            $transaction->paymentMethod->resolvedImageUrl,
        );
    }

    public function testFindMapsLanguage(): void
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(456);
        $sdkTransaction->setLinkedSpaceId(123);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLanguage('de-CH');

        $this->sdkTransactionsService->method('getPaymentTransactionsId')->willReturn($sdkTransaction);

        $this->assertSame('de-CH', $this->gateway->find(123, 456)->language);
    }

    /**
     * find() must read the billing and shipping identities from their own
     * addresses, so a stored transaction reports the shipping recipient and
     * not the billing contact on its shipping side.
     */
    public function testFindMapsBillingAndShippingIdentitiesFromTheirOwnAddresses(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkBilling = new SdkAddress();
        $sdkBilling->setCity('Zurich');
        $sdkBilling->setGivenName('Bill');
        $sdkBilling->setFamilyName('Biller');
        $sdkBilling->setEmailAddress('billing@example.com');
        $sdkBilling->setOrganizationName('Billing Co');

        $sdkShipping = new SdkAddress();
        $sdkShipping->setCity('Lucerne');
        $sdkShipping->setGivenName('Sam');
        $sdkShipping->setFamilyName('Shipper');
        $sdkShipping->setOrganizationName('Shipping Co');

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setBillingAddress($sdkBilling);
        $sdkTransaction->setShippingAddress($sdkShipping);

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertSame('Zurich', $transaction->billingAddress->city);
        $this->assertSame('Biller', $transaction->billingPersonalDetails->familyName);
        $this->assertSame('billing@example.com', $transaction->billingPersonalDetails->emailAddress);
        $this->assertSame('Billing Co', $transaction->billingCompanyDetails->organizationName);

        $this->assertSame('Lucerne', $transaction->shippingAddress->city);
        $this->assertSame('Shipper', $transaction->shippingPersonalDetails->familyName);
        $this->assertSame('Sam', $transaction->shippingPersonalDetails->givenName);
        $this->assertSame('Shipping Co', $transaction->shippingCompanyDetails->organizationName);
    }

    /**
     * Verifies that a transaction without a payment connector configuration maps
     * without error, leaving the payment method snapshot null while the
     * environment snapshot is still built from whatever the payload carries.
     */
    public function testFindLeavesPaymentMethodNullWhenConnectorConfigurationIsMissing(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::PENDING);
        $sdkTransaction->setLinkedSpaceId($spaceId);

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertNull($transaction->paymentMethod);

        $this->assertInstanceOf(TransactionEnvironment::class, $transaction->environment);
        $this->assertNull($transaction->environment->spaceViewId);
        $this->assertNull($transaction->environment->language);
    }

    /**
     * Verifies that a payment connector configuration without an embedded payment
     * method configuration still yields a snapshot, with the unavailable fields null.
     */
    public function testFindMapsPartialPaymentConnectorConfiguration(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkConnector = new SdkPaymentConnector();
        $sdkConnector->setId(31);

        $sdkConnectorConfiguration = new SdkPaymentConnectorConfiguration();
        $sdkConnectorConfiguration->setConnector($sdkConnector);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setLanguage('en-US');
        $sdkTransaction->setPaymentConnectorConfiguration($sdkConnectorConfiguration);

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionPaymentMethod::class, $transaction->paymentMethod);
        $this->assertSame(31, $transaction->paymentMethod->connectorId);
        $this->assertNull($transaction->paymentMethod->paymentMethodId);
        $this->assertNull($transaction->paymentMethod->resolvedImageUrl);

        $this->assertInstanceOf(TransactionEnvironment::class, $transaction->environment);
        $this->assertNull($transaction->environment->spaceViewId);
        $this->assertSame('en-US', $transaction->environment->language);
    }

    /**
     * Verifies that a line item's discountIncludingTax is mapped back onto
     * the domain LineItem when reading a transaction.
     */
    public function testFindMapsLineItemDiscountIncludingTax(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkLineItem = new SdkLineItemResponse();
        $sdkLineItem->setUniqueId('SKU-1');
        $sdkLineItem->setSku('SKU-1');
        $sdkLineItem->setName('Discounted Product');
        $sdkLineItem->setQuantity(1.0);
        $sdkLineItem->setAmountIncludingTax(90.00);
        $sdkLineItem->setUnitPriceIncludingTax(90.00);
        $sdkLineItem->setDiscountIncludingTax(10.00);
        $sdkLineItem->setType(SdkLineItemType::PRODUCT);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setLineItems([$sdkLineItem]);

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertSame(10.00, $transaction->lineItems[0]->discountIncludingTax);
    }

    public function testFindWrapsApiExceptionOn500(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willThrowException(new ApiException('Internal Server Error', 500));

        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Gateway: Failed to find transaction'));

        $this->expectException(TransactionException::class);
        $this->gateway->find($spaceId, $transactionId);
    }

    public function testFindReturnsNullOn404ApiException(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId)
            ->willThrowException(new ApiException('Not Found', 404));

        // The IDs live in the context now, not in the message text.
        $this->logger->expects($this->once())
            ->method('debug')
            ->with(
                $this->stringContains('Transaction not found'),
                $this->callback(function (array $context) use ($spaceId, $transactionId): bool {
                    $this->assertSame($spaceId, $context['spaceId']);
                    $this->assertSame($transactionId, $context['transactionId']);

                    return true;
                }),
            );

        $result = $this->gateway->find($spaceId, $transactionId);
        $this->assertNull($result);
    }

    /**
     * Verifies that the search method correctly constructs the 'order' parameter
     * using a colon separator as required by Wallee API V2.
     *
     * @return void
     */
    public function testSearchUsesColonForOrder(): void
    {
        $spaceId = 123;
        $criteria = new \Wallee\PluginCore\Transaction\TransactionSearchCriteria();
        $criteria->sortField = 'createdOn';
        $criteria->sortOrder = 'DESC';
        $criteria->limit = 10;

        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsSearch')
            ->with(
                $this->equalTo($spaceId),
                $this->equalTo(self::EXPECTED_EXPAND),
                $this->equalTo(10),
                $this->equalTo(null),
                $this->equalTo('createdOn:DESC'), // Assert colon separator
                $this->equalTo(''),
            )
            ->willReturn([]);

        $this->gateway->search($spaceId, $criteria);
    }

    private function buildMinimalContext(): TransactionContext
    {
        $context = new TransactionContext();
        $context->spaceId = 123;
        $context->merchantReference = 'UPDATE-TEST';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->customerId = 'CUST-1';
        $context->billingAddress = new Address();
        $context->billingAddress->city = 'Winterthur';
        $context->billingAddress->country = 'CH';

        return $context;
    }

    private function readTransaction(int $id, int $version): Transaction
    {
        $transaction = new Transaction();
        $transaction->id = $id;
        $transaction->version = $version;

        return $transaction;
    }

    /**
     * create() must use the shipping-specific identity for the shipping
     * address when the context provides it, instead of the billing
     * identity (WAL-501325: the shipping address previously always carried
     * the billing contact's name/company).
     */
    public function testCreateTransactionUsesShippingSpecificIdentityForShippingAddressWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(
            emailAddress: 'billing@example.com',
            familyName: 'Biller',
            givenName: 'Bill',
        );
        $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Billing Co');

        $context->shippingAddress = new Address();
        $context->shippingAddress->city = 'Zurich';
        $context->shippingAddress->country = 'CH';
        $context->shippingPersonalDetails = new PersonalDetails(
            emailAddress: 'ship@example.com',
            familyName: 'Shipper',
            givenName: 'Sam',
        );
        $context->shippingCompanyDetails = new CompanyDetails(organizationName: 'Shipping Co');

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(782);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $billing = $create->getBillingAddress();
                    $shipping = $create->getShippingAddress();
                    return $billing->getFamilyName() === 'Biller'
                        && $billing->getOrganizationName() === 'Billing Co'
                        && $shipping->getFamilyName() === 'Shipper'
                        && $shipping->getGivenName() === 'Sam'
                        && $shipping->getOrganizationName() === 'Shipping Co';
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * create() must fall back to the billing identity for the shipping
     * address when the context has no shipping-specific identity set, so
     * shops that have not populated the new fields keep the previous
     * behaviour.
     */
    public function testCreateTransactionFallsBackToBillingIdentityForShippingAddressWhenNotSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(
            emailAddress: 'billing@example.com',
            familyName: 'Biller',
            givenName: 'Bill',
        );
        $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Billing Co');

        $context->shippingAddress = new Address();
        $context->shippingAddress->city = 'Zurich';
        $context->shippingAddress->country = 'CH';

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(783);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $shipping = $create->getShippingAddress();
                    return $shipping->getFamilyName() === 'Biller'
                        && $shipping->getOrganizationName() === 'Billing Co';
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * update() must use the shipping-specific identity for the shipping
     * address when the context provides it, mirroring create(). This is
     * the path WAL-501325 actually reported: the transaction is created
     * before the shipping address is finalized, then updated via
     * patchPaymentTransactionsId() as the quote changes.
     */
    public function testUpdateTransactionUsesShippingSpecificIdentityForShippingAddressWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(
            emailAddress: 'billing@example.com',
            familyName: 'Biller',
            givenName: 'Bill',
        );
        $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Billing Co');

        $context->shippingAddress = new Address();
        $context->shippingAddress->city = 'Zurich';
        $context->shippingAddress->country = 'CH';
        $context->shippingPersonalDetails = new PersonalDetails(
            emailAddress: 'ship@example.com',
            familyName: 'Shipper',
            givenName: 'Sam',
        );
        $context->shippingCompanyDetails = new CompanyDetails(organizationName: 'Shipping Co');

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(784);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(2);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                456,
                $this->equalTo(123),
                $this->callback(function ($pending) {
                    $billing = $pending->getBillingAddress();
                    $shipping = $pending->getShippingAddress();
                    return $billing->getFamilyName() === 'Biller'
                        && $billing->getOrganizationName() === 'Billing Co'
                        && $shipping->getFamilyName() === 'Shipper'
                        && $shipping->getGivenName() === 'Sam'
                        && $shipping->getOrganizationName() === 'Shipping Co';
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * update() must fall back to the billing identity for the shipping
     * address when the context has no shipping-specific identity set, so
     * shops that have not populated the new fields keep the previous
     * behaviour.
     */
    public function testUpdateTransactionFallsBackToBillingIdentityForShippingAddressWhenNotSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(
            emailAddress: 'billing@example.com',
            familyName: 'Biller',
            givenName: 'Bill',
        );
        $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Billing Co');

        $context->shippingAddress = new Address();
        $context->shippingAddress->city = 'Zurich';
        $context->shippingAddress->country = 'CH';

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(785);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(2);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                456,
                $this->equalTo(123),
                $this->callback(function ($pending) {
                    $shipping = $pending->getShippingAddress();
                    return $shipping->getFamilyName() === 'Biller'
                        && $shipping->getOrganizationName() === 'Billing Co';
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * When only the shipping name is set, the shipping address must not
     * inherit the billing company: a private recipient of a company order
     * would otherwise receive the parcel under the billing company's name.
     */
    public function testCreateTransactionDoesNotInheritBillingCompanyWhenOnlyShippingNameIsSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $billing = $create->getBillingAddress();
                    $shipping = $create->getShippingAddress();
                    return $billing->getOrganizationName() === 'Billing Co'
                        && $shipping->getFamilyName() === 'Shipper'
                        && $shipping->getOrganizationName() === null;
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(786, 1));

        $this->gateway->create($context);
    }

    /**
     * When only the shipping company is set, the shipping address must not
     * inherit the billing contact's name.
     */
    public function testCreateTransactionDoesNotInheritBillingNameWhenOnlyShippingCompanyIsSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingCompanyDetails = new CompanyDetails(organizationName: 'Shipping Co');

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $billing = $create->getBillingAddress();
                    $shipping = $create->getShippingAddress();
                    return $billing->getFamilyName() === 'Biller'
                        && $shipping->getOrganizationName() === 'Shipping Co'
                        && $shipping->getFamilyName() === null
                        && $shipping->getGivenName() === null;
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(787, 1));

        $this->gateway->create($context);
    }

    /**
     * update() applies the same rule as create(): a shipping name alone
     * does not pull in the billing company.
     */
    public function testUpdateTransactionDoesNotInheritBillingCompanyWhenOnlyShippingNameIsSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                456,
                $this->equalTo(123),
                $this->callback(function ($pending) {
                    $shipping = $pending->getShippingAddress();
                    return $shipping->getFamilyName() === 'Shipper'
                        && $shipping->getOrganizationName() === null;
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(788, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * create() must ask the API to include the addresses in its response, so
     * the returned transaction carries billing and shipping data like find().
     */
    public function testCreateTransactionRequestsAddressesInResponse(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->anything(),
                $this->callback(fn ($expand) => is_array($expand)
                    && in_array('billingAddress', $expand, true)
                    && in_array('shippingAddress', $expand, true)),
            )
            ->willReturn($this->buildPendingSdkTransaction(789, 1));

        $this->gateway->create($context);
    }

    /**
     * update() must ask the API to include the addresses in its response, so
     * the transaction returned by upsert() carries billing and shipping data.
     */
    public function testUpdateTransactionRequestsAddressesInResponse(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                456,
                $this->equalTo(123),
                $this->anything(),
                $this->callback(fn ($expand) => is_array($expand)
                    && in_array('billingAddress', $expand, true)
                    && in_array('shippingAddress', $expand, true)),
            )
            ->willReturn($this->buildPendingSdkTransaction(790, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    private function buildContextWithBillingIdentityAndShippingAddress(): TransactionContext
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(
            emailAddress: 'billing@example.com',
            familyName: 'Biller',
            givenName: 'Bill',
        );
        $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Billing Co');

        $context->shippingAddress = new Address();
        $context->shippingAddress->city = 'Zurich';
        $context->shippingAddress->country = 'CH';

        return $context;
    }

    private function buildPendingSdkTransaction(int $id, int $version): SdkTransaction
    {
        $sdkTx = new SdkTransaction();
        $sdkTx->setId($id);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion($version);
        $sdkTx->setState(SdkTransactionState::PENDING);

        return $sdkTx;
    }

    /**
     * invoiceMerchantReference must also reach the SDK payload on update,
     * mirroring the create() mapping.
     */
    public function testCreateSendsCustomerIdWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = 'CUST-1';

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getCustomerId() === 'CUST-1'),
            )
            ->willReturn($this->buildPendingSdkTransaction(801, 1));

        $this->gateway->create($context);
    }

    /**
     * A guest has no customer ID: nothing is set, so guests never share one
     * placeholder customer (and with it each other's saved payment methods).
     */
    #[DataProvider('missingCustomerIdProvider')]
    public function testCreateLeavesCustomerIdUnsetWithoutOne(?string $customerId): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = $customerId;

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getCustomerId() === null),
            )
            ->willReturn($this->buildPendingSdkTransaction(802, 1));

        $this->gateway->create($context);
    }

    public function testUpdateSendsCustomerIdWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = 'CUST-1';

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                $this->equalTo(456),
                $this->equalTo(123),
                $this->callback(fn ($pending) => $pending->getCustomerId() === 'CUST-1'),
            )
            ->willReturn($this->buildPendingSdkTransaction(456, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    #[DataProvider('missingCustomerIdProvider')]
    public function testUpdateLeavesCustomerIdUnsetWithoutOne(?string $customerId): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = $customerId;

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                $this->equalTo(456),
                $this->equalTo(123),
                $this->callback(fn ($pending) => $pending->getCustomerId() === null),
            )
            ->willReturn($this->buildPendingSdkTransaction(456, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function missingCustomerIdProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'whitespace' => ['  '],
        ];
    }

    public function testUpdateMapsInvoiceMerchantReferenceWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->invoiceMerchantReference = 'INV-002';

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(791);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(2);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                456,
                $this->equalTo(123),
                $this->callback(fn ($pending) => $pending->getInvoiceMerchantReference() === 'INV-002'),
            )
            ->willReturn($sdkTx);

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * metaData and allowedPaymentMethodConfigurations must also reach the SDK
     * payload on update, mirroring the create() mapping.
     */
    public function testUpdateMapsMetaDataAndAllowedPaymentMethodConfigurationsWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->metaData = ['orderSource' => 'web'];
        $context->allowedPaymentMethodConfigurations = [111, 222];

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(786);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(2);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionsService->expects($this->once())
            ->method('patchPaymentTransactionsId')
            ->with(
                456,
                $this->equalTo(123),
                $this->callback(function ($pending) {
                    return $pending->getMetaData() === ['orderSource' => 'web']
                        && $pending->getAllowedPaymentMethodConfigurations() === [111, 222];
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    public function testUpdateMarksVersionConflictAsRetryable(): void
    {
        $this->sdkTransactionsService->method('patchPaymentTransactionsId')
            ->willThrowException(new ApiException('Conflict', 409));

        try {
            $this->gateway->update($this->readTransaction(456, 1), $this->buildMinimalContext());
            $this->fail('Expected a TransactionException to be thrown.');
        } catch (TransactionException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertTrue($e->isConflict());
        }
    }

    public function testUpdateMarksConnectionExceptionAsRetryable(): void
    {
        $this->sdkTransactionsService->method('patchPaymentTransactionsId')
            ->willThrowException(new ApiException('Connection failed', 0));

        try {
            $this->gateway->update($this->readTransaction(456, 1), $this->buildMinimalContext());
            $this->fail('Expected a TransactionException to be thrown.');
        } catch (TransactionException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertFalse($e->isConflict(), 'A lost connection is not a conflict.');
        }
    }

    public function testUpdateDoesNotMarkGenericFailureAsRetryable(): void
    {
        $this->sdkTransactionsService->method('patchPaymentTransactionsId')
            ->willThrowException(new \RuntimeException('Something else went wrong.'));

        try {
            $this->gateway->update($this->readTransaction(456, 1), $this->buildMinimalContext());
            $this->fail('Expected a TransactionException to be thrown.');
        } catch (TransactionException $e) {
            $this->assertFalse($e->isRetryable());
        }
    }

    private function minimalSdkTransaction(int $transactionId, int $spaceId): SdkTransaction
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::PENDING);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setLanguage('en-US');

        return $sdkTransaction;
    }

    public function testFindRequestsTheRelatedEntitiesTheApiOmitsByDefault(): void
    {
        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with(456, 1, self::EXPECTED_EXPAND)
            ->willReturn($this->minimalSdkTransaction(456, 1));

        $this->assertNotNull($this->gateway->find(1, 456));
    }

    public function testGetRequestsTheRelatedEntitiesTheApiOmitsByDefault(): void
    {
        $this->sdkTransactionsService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with(456, 1, self::EXPECTED_EXPAND)
            ->willReturn($this->minimalSdkTransaction(456, 1));

        $this->assertSame(456, $this->gateway->get(1, 456)->id);
    }

    public function testSearchForAMerchantReferenceCreatedAfterADateSendsBothTerms(): void
    {
        $query = $this->capturedTransactionQuery(new TransactionSearchCriteria(filters: [
            'merchantReference' => '10000123',
            new SearchFilter('createdOn', SearchOperator::GREATER_THAN, new \DateTimeImmutable('2026-09-03T00:00:00+02:00')),
        ]));

        // Terms separated by a space must all match.
        $this->assertSame('merchantReference:"10000123" createdOn:>"2026-09-03T00:00:00+02:00"', $query);
    }

    public function testSearchAllowsTwoFiltersOnOneFieldForARange(): void
    {
        $query = $this->capturedTransactionQuery(new TransactionSearchCriteria(filters: [
            new SearchFilter('createdOn', SearchOperator::GREATER_THAN_OR_EQUAL, new \DateTimeImmutable('2026-01-01T00:00:00Z')),
            new SearchFilter('createdOn', SearchOperator::LESS_THAN, new \DateTimeImmutable('2026-02-01T00:00:00Z')),
        ]));

        $this->assertSame('createdOn:>="2026-01-01T00:00:00+00:00" createdOn:<"2026-02-01T00:00:00+00:00"', $query);
    }

    public function testSearchSendsEachOperatorInTheQuerySyntax(): void
    {
        $query = $this->capturedTransactionQuery(new TransactionSearchCriteria(filters: [
            new SearchFilter('state', SearchOperator::NOT_EQUALS, 'FAILED'),
            new SearchFilter('merchantReference', SearchOperator::CONTAINS, 'DEMO-'),
            new SearchFilter('merchantReference', SearchOperator::NOT_CONTAINS, 'TEST'),
            new SearchFilter('authorizationAmount', SearchOperator::LESS_THAN_OR_EQUAL, 99.5),
            new SearchFilter('completedOn', SearchOperator::IS_NULL),
            new SearchFilter('failedOn', SearchOperator::IS_NOT_NULL),
        ]));

        $this->assertSame(
            '-state:"FAILED" merchantReference:~"DEMO-" -merchantReference:~"TEST" authorizationAmount:<=99.5 completedOn:* -failedOn:*',
            $query,
        );
    }

    public function testSearchSendsKeyValueEntriesAsEquality(): void
    {
        $query = $this->capturedTransactionQuery(new TransactionSearchCriteria(filters: [
            'state' => 'FULFILL',
            'customerId' => 'C 1',
            'spaceViewId' => 7,
            'autoConfirmationEnabled' => false,
        ]));

        $this->assertSame('state:"FULFILL" customerId:"C 1" spaceViewId:7 autoConfirmationEnabled:false', $query);
    }

    public function testSearchQuotesAValueContainingDoubleQuotesWithSingleQuotes(): void
    {
        $query = $this->capturedTransactionQuery(new TransactionSearchCriteria(filters: ['merchantReference' => 'say "hi"']));

        $this->assertSame("merchantReference:'say \"hi\"'", $query);
    }

    public function testSearchRejectsAValueContainingBothKindsOfQuotes(): void
    {
        $this->sdkTransactionsService->expects($this->never())->method('getPaymentTransactionsSearch');
        $this->expectException(\InvalidArgumentException::class);

        $this->gateway->search(123, new TransactionSearchCriteria(filters: ['merchantReference' => "it's \"x\""]));
    }

    public function testSearchRejectsAListEntryThatIsNotASearchFilter(): void
    {
        $this->sdkTransactionsService->expects($this->never())->method('getPaymentTransactionsSearch');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Search filter #0 is neither a SearchFilter nor keyed by a field name.');

        $this->gateway->search(123, new TransactionSearchCriteria(filters: ['FULFILL']));
    }

    public function testSearchSortsDescendingUnlessAscendingIsAsked(): void
    {
        $orders = [];
        $this->sdkTransactionsService->method('getPaymentTransactionsSearch')
            ->willReturnCallback(function (int $space, $expand, $limit, $offset, ?string $order) use (&$orders): array {
                $orders[] = $order;
                return [];
            });

        $this->gateway->search(123, new TransactionSearchCriteria(sortField: 'createdOn', sortOrder: null));
        $this->gateway->search(123, new TransactionSearchCriteria(sortField: 'createdOn', sortOrder: 'asc'));
        $this->gateway->search(123, new TransactionSearchCriteria(sortField: null));

        $this->assertSame(['createdOn:DESC', 'createdOn:ASC', null], $orders);
    }

    private function capturedTransactionQuery(TransactionSearchCriteria $criteria): string
    {
        $captured = null;
        $this->sdkTransactionsService->expects($this->once())->method('getPaymentTransactionsSearch')
            ->willReturnCallback(function (int $space, $expand, $limit, $offset, $order, string $query) use (&$captured): array {
                $captured = $query;
                return [];
            });

        $this->gateway->search(123, $criteria);

        return $captured;
    }

    public function testUpdateLineItemsMapsAFailedChange(): void
    {
        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Declined by the issuer']);
        $sdkVersion = $this->sdkLineItemVersion(SdkTransactionLineItemVersionState::FAILED);
        $sdkVersion->setFailureReason($failureReason);
        $this->sdkLineItemVersionsService->method('postPaymentTransactionsLineItemVersions')->willReturn($sdkVersion);

        $version = $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));

        $this->assertSame(LineItemVersionState::FAILED, $version->state);
        $this->assertSame('Declined by the issuer', $version->failureReason?->localize('en-US'));
    }

    public function testUpdateLineItemsSendsTheNewListAndReturnsTheChange(): void
    {
        $this->sdkLineItemVersionsService->expects($this->once())
            ->method('postPaymentTransactionsLineItemVersions')
            ->with(1, $this->callback(static fn (SdkTransactionLineItemVersionCreate $sent): bool => $sent->getTransaction() === 456
                && count($sent->getLineItems()) === 1
                && $sent->getLineItems()[0]->getUniqueId() === 'shirt'
                && $sent->getLineItems()[0]->getAmountIncludingTax() === 30.00))
            ->willReturn($this->sdkLineItemVersion(SdkTransactionLineItemVersionState::SUCCESSFUL));

        $version = $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));

        $this->assertSame(9, $version->id);
        $this->assertSame(456, $version->linkedTransactionId);
        $this->assertSame(LineItemVersionState::SUCCESSFUL, $version->state);
        $this->assertSame(30.00, $version->amount);
        $this->assertNull($version->failureReason);
    }

    /**
     * The API ignores the line items of a request that repeats an external ID.
     */
    public function testUpdateLineItemsUsesANewExternalIdForEveryCall(): void
    {
        $externalIds = [];
        $this->sdkLineItemVersionsService->method('postPaymentTransactionsLineItemVersions')->willReturnCallback(
            function (int $spaceId, SdkTransactionLineItemVersionCreate $sent) use (&$externalIds): SdkTransactionLineItemVersion {
                $externalIds[] = $sent->getExternalId();

                return $this->sdkLineItemVersion(SdkTransactionLineItemVersionState::SUCCESSFUL);
            },
        );

        $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));
        $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));

        $this->assertCount(2, array_unique($externalIds));
    }

    public function testUpdateLineItemsWrapsApiErrors(): void
    {
        $this->sdkLineItemVersionsService->method('postPaymentTransactionsLineItemVersions')->willThrowException(new \RuntimeException('Total too high'));

        $this->expectException(TransactionException::class);

        $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));
    }

    private function sdkLineItemVersion(string $state): SdkTransactionLineItemVersion
    {
        $sdkVersion = new SdkTransactionLineItemVersion();
        $sdkVersion->setId(9);
        $sdkVersion->setLinkedTransaction(456);
        $sdkVersion->setState($state);
        $sdkVersion->setAmount(30.00);

        return $sdkVersion;
    }

    private function shirt(): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = 'shirt';
        $item->sku = 'shirt';
        $item->name = 'T-shirt';
        $item->quantity = 1;
        $item->type = LineItem::TYPE_PRODUCT;
        $item->amountIncludingTax = 30.00;

        return $item;
    }

    public function testCreateSendsCleanAddressAndShippingMethod(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingAddress->street = "Bahnhofstrasse\u{200B} 1";
        $context->shippingMethod = "Standard\x00" . str_repeat('a', 250);

        $this->sdkTransactionsService->expects($this->once())
            ->method('postPaymentTransactions')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getBillingAddress()->getStreet() === 'Bahnhofstrasse 1'
                    && $create->getShippingMethod() === 'Standard' . str_repeat('a', 192)),
            )
            ->willReturn($this->buildPendingSdkTransaction(803, 1));

        $this->gateway->create($context);
    }
}
