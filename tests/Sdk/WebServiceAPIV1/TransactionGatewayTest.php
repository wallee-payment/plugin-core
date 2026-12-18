<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV1;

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
use Wallee\PluginCore\Sdk\WebServiceAPIV1\TransactionGateway;
use Wallee\PluginCore\Settings\IntegrationMode;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\LineItemVersion\State as LineItemVersionState;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionEnvironment;
use Wallee\PluginCore\Transaction\TransactionPaymentMethod;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Http\ConnectionException;
use Wallee\Sdk\Model\Address as SdkAddress;
use Wallee\Sdk\Model\CriteriaOperator as SdkCriteriaOperator;
use Wallee\Sdk\Model\EntityQuery as SdkEntityQuery;
use Wallee\Sdk\Model\EntityQueryFilterType as SdkEntityQueryFilterType;
use Wallee\Sdk\Model\EntityQueryOrderByType as SdkEntityQueryOrderByType;
use Wallee\Sdk\Model\FailureReason as SdkFailureReason;
use Wallee\Sdk\Model\LineItem as SdkLineItemResponse;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\PaymentConnectorConfiguration as SdkPaymentConnectorConfiguration;
use Wallee\Sdk\Model\PaymentMethodConfiguration as SdkConfiguration;
use Wallee\Sdk\Model\Transaction as SdkTransaction;
use Wallee\Sdk\Model\TransactionCreate as SdkTransactionCreate;
use Wallee\Sdk\Model\TransactionLineItemVersion as SdkTransactionLineItemVersion;
use Wallee\Sdk\Model\TransactionLineItemVersionCreate as SdkTransactionLineItemVersionCreate;
use Wallee\Sdk\Model\TransactionLineItemVersionState as SdkTransactionLineItemVersionState;
use Wallee\Sdk\Model\TransactionPending as SdkTransactionPending;
use Wallee\Sdk\Model\TransactionState as SdkTransactionState;
use Wallee\Sdk\Service\TransactionIframeService as SdkTransactionIframeService;
use Wallee\Sdk\Service\TransactionLightboxService as SdkTransactionLightboxService;
use Wallee\Sdk\Service\TransactionLineItemVersionService as SdkTransactionLineItemVersionService;
use Wallee\Sdk\Service\TransactionPaymentPageService as SdkTransactionPaymentPageService;
use Wallee\Sdk\Service\TransactionService as SdkTransactionService;
use Wallee\Sdk\VersioningException;

class TransactionGatewayTest extends TestCase
{
    private TransactionGateway $gateway;
    private MockObject|LoggerInterface $logger;
    private MockObject|SdkTransactionLineItemVersionService $sdkLineItemVersionService;
    private MockObject|SdkProvider $sdkProvider;
    private MockObject|SdkTransactionService $sdkTransactionService;
    private MockObject|Settings $settings;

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

    private function buildPendingSdkTransaction(int $id, int $version): SdkTransaction
    {
        $sdkTx = new SdkTransaction();
        $sdkTx->setId($id);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion($version);
        $sdkTx->setState(SdkTransactionState::PENDING);

        return $sdkTx;
    }

    private function captureTransactionSearch(TransactionSearchCriteria $criteria): SdkEntityQuery
    {
        $captured = null;
        $this->sdkTransactionService->expects($this->once())->method('search')
            ->willReturnCallback(function (int $spaceId, SdkEntityQuery $query) use (&$captured): array {
                $captured = $query;
                return [];
            });

        $this->gateway->search(1, $criteria);

        return $captured;
    }

    /**
     * @return array<string, array{0: IntegrationMode, 1: class-string, 2: string}>
     */
    public static function integrationModeProvider(): array
    {
        return [
            'Payment Page' => [
                IntegrationMode::PAYMENT_PAGE,
                SdkTransactionPaymentPageService::class,
                'paymentPageUrl',
            ],
            'Iframe' => [
                IntegrationMode::IFRAME,
                SdkTransactionIframeService::class,
                'javascriptUrl',
            ],
            'Lightbox' => [
                IntegrationMode::LIGHTBOX,
                SdkTransactionLightboxService::class,
                'javascriptUrl',
            ],
        ];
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

    private function readTransaction(int $id, int $version): Transaction
    {
        $transaction = new Transaction();
        $transaction->id = $id;
        $transaction->version = $version;

        return $transaction;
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

    protected function setUp(): void
    {
        $this->sdkTransactionService = $this->createMock(SdkTransactionService::class);
        $this->sdkLineItemVersionService = $this->createMock(SdkTransactionLineItemVersionService::class);

        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->sdkProvider->method('getService')
            ->willReturnMap([
                [SdkTransactionLineItemVersionService::class, $this->sdkLineItemVersionService],
                [SdkTransactionService::class, $this->sdkTransactionService],
            ]);

        $this->logger = $this->createMock(LoggerInterface::class);
        $this->settings = $this->createMock(Settings::class);

        $this->gateway = new TransactionGateway(
            $this->sdkProvider,
            $this->logger,
            $this->settings,
        );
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

    /**
     * A guest has no customer ID: nothing is set, so guests never share one
     * placeholder customer (and with it each other's saved payment methods).
     */
    #[DataProvider('missingCustomerIdProvider')]
    public function testCreateLeavesCustomerIdUnsetWithoutOne(?string $customerId): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = $customerId;

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getCustomerId() === null),
            )
            ->willReturn($this->buildPendingSdkTransaction(802, 1));

        $this->gateway->create($context);
    }

    public function testCreateSendsCleanAddressAndShippingMethod(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingAddress->street = "Bahnhofstrasse\u{200B} 1";
        $context->shippingMethod = "Standard\x00" . str_repeat('a', 250);

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getBillingAddress()->getStreet() === 'Bahnhofstrasse 1'
                    && $create->getShippingMethod() === 'Standard' . str_repeat('a', 192)),
            )
            ->willReturn($this->buildPendingSdkTransaction(803, 1));

        $this->gateway->create($context);
    }

    /**
     * invoiceMerchantReference must also reach the SDK payload on update,
     * mirroring the create() mapping.
     */
    public function testCreateSendsCustomerIdWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = 'CUST-1';

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getCustomerId() === 'CUST-1'),
            )
            ->willReturn($this->buildPendingSdkTransaction(801, 1));

        $this->gateway->create($context);
    }

    /**
     * When only the shipping name is set, the shipping address must not
     * inherit the billing company.
     */
    public function testCreateTransactionDoesNotInheritBillingCompanyWhenOnlyShippingNameIsSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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
     * create() must fall back to the billing identity for the shipping
     * address when neither shipping detail is set.
     */
    public function testCreateTransactionFallsBackToBillingIdentityForShippingAddressWhenNotSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionCreate $create) {
                    $shipping = $create->getShippingAddress();
                    return $shipping->getFamilyName() === 'Biller'
                        && $shipping->getOrganizationName() === 'Billing Co';
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(783, 1));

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

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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
     * invoiceMerchantReference must reach the SDK transaction when the
     * context provides it: it was previously settable on TransactionContext
     * but never forwarded to the API.
     */
    public function testCreateTransactionMapsInvoiceMerchantReferenceWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');
        $context->invoiceMerchantReference = 'INV-001';

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(789);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getInvoiceMerchantReference() === 'INV-001'),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    /**
     * Verifies that line item types are correctly mapped to SDK types.
     */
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
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');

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

        // Mock SDK creation to capture the object
        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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

    public function testCreateTransactionMapsMetaDataAndAllowedPaymentMethodConfigurationsWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');
        $context->metaData = ['orderSource' => 'web'];
        $context->allowedPaymentMethodConfigurations = [111, 222];

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(786);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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
     * Without an invoiceMerchantReference, the field must be omitted from
     * the SDK payload rather than sent as an explicit null.
     */
    public function testCreateTransactionOmitsInvoiceMerchantReferenceWhenNull(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(790);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
            ->with(
                $this->equalTo(123),
                $this->callback(fn (SdkTransactionCreate $create) => $create->getInvoiceMerchantReference() === null),
            )
            ->willReturn($sdkTx);

        $this->gateway->create($context);
    }

    public function testCreateTransactionOmitsMetaDataAndAllowedPaymentMethodConfigurationsWhenEmpty(): void
    {
        $context = $this->buildMinimalContext();
        $context->billingPersonalDetails = new PersonalDetails(emailAddress: 'test@example.com');

        $sdkTx = new SdkTransaction();
        $sdkTx->setId(787);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(1);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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

    /**
     * With no metaData or allowedPaymentMethodConfigurations set, both fields
     * must be omitted from the SDK payload rather than sent as empty arrays.
     */
    public function testCreateTransactionSendsAutoConfirmationOnlyWhenEnabled(): void
    {
        $sent = [];
        $this->sdkTransactionService->method('create')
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

    /**
     * create() must use the shipping recipient's identity for the shipping
     * address when the context provides it, instead of the billing identity.
     */
    public function testCreateTransactionUsesShippingSpecificIdentityForShippingAddressWhenSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');
        $context->shippingCompanyDetails = new CompanyDetails(organizationName: 'Shipping Co');

        $this->sdkTransactionService->expects($this->once())
            ->method('create')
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
            ->willReturn($this->buildPendingSdkTransaction(782, 1));

        $this->gateway->create($context);
    }

    public function testFetchAvailablePaymentMethodsUsesSettingsMode(): void
    {
        $spaceId = 123;
        $transactionId = 999;

        // Simulate Setting = IFRAME
        $this->settings->method('getIntegrationMode')
            ->willReturn(IntegrationMode::IFRAME);

        // Mock SDK Response
        $sdkItem = new SdkConfiguration();
        $sdkItem->setId(55);
        $sdkItem->setLinkedSpaceId($spaceId);
        $sdkItem->setState(\Wallee\Sdk\Model\CreationEntityState::ACTIVE);
        $sdkItem->setResolvedTitle(['en-US' => 'Invoice']);

        // Expect Gateway to pass 'iframe' string to SDK
        $this->sdkTransactionService->expects($this->once())
            ->method('fetchPaymentMethods')
            ->with($spaceId, $transactionId, 'iframe')
            ->willReturn([$sdkItem]);

        // Run
        $results = $this->gateway->getAvailablePaymentMethods($spaceId, $transactionId, );

        $this->assertCount(1, $results, );
        $this->assertEquals(55, $results->first()->id, );
    }

    #[DataProvider('integrationModeProvider')]
    public function testFetchPaymentUrlDelegatesToCorrectService(
        IntegrationMode $mode,
        string $serviceClass,
        string $methodName,
    ): void {
        $spaceId = 1;
        $txId = 2;
        $expectedUrl = 'https://wallee.com/pay';

        // Configure Settings
        $this->settings->method('getIntegrationMode')->willReturn($mode);

        // Mock the specific service
        /** @var class-string $serviceClass */
        $specificServiceMock = $this->createMock($serviceClass);
        $specificServiceMock->expects($this->once())
            ->method($methodName)
            ->with($spaceId, $txId)
            ->willReturn($expectedUrl);

        // RE-CREATE Provider Mock for this specific test
        $cleanSdkProvider = $this->createMock(SdkProvider::class);
        $cleanSdkProvider->method('getService')
            ->willReturnMap([
                [SdkTransactionService::class, $this->sdkTransactionService],
                [$serviceClass, $specificServiceMock],
            ]);

        // RE-CREATE Gateway with clean provider
        $cleanGateway = new TransactionGateway(
            $cleanSdkProvider,
            $this->logger,
            $this->settings,
        );

        // Run Test
        $url = $cleanGateway->getPaymentUrl($spaceId, $txId);

        $this->assertEquals($expectedUrl, $url);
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

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertNull($transaction->paymentMethod);

        $this->assertInstanceOf(TransactionEnvironment::class, $transaction->environment);
        $this->assertNull($transaction->environment->spaceViewId);
        $this->assertNull($transaction->environment->language);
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

        $sdkTransaction = $this->buildPendingSdkTransaction($transactionId, 1);
        $sdkTransaction->setBillingAddress($sdkBilling);
        $sdkTransaction->setShippingAddress($sdkShipping);

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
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

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertEquals('Insufficient funds', $transaction->failureReason->localize('en-US'));
        $this->assertEquals('Payment failed, please try again.', $transaction->userFailureMessage->localize('en-US'));

        $this->assertEquals($now->getTimestamp(), $transaction->createdOn->getTimestamp());
        $this->assertEquals($now->getTimestamp(), $transaction->failedOn->getTimestamp());
    }

    /**
     * Verifies that the environment and payment method snapshots are populated
     * from the SDK payload when it carries the full context.
     */
    public function testFindMapsEnvironmentAndPaymentMethodSnapshots(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkPaymentMethodConfiguration = new SdkConfiguration();
        $sdkPaymentMethodConfiguration->setId(88);
        $sdkPaymentMethodConfiguration->setResolvedImageUrl('https://gateway.test/s/1/resource/payment/visa.svg');

        $sdkConnectorConfiguration = new SdkPaymentConnectorConfiguration();
        $sdkConnectorConfiguration->setPaymentMethodConfiguration($sdkPaymentMethodConfiguration);
        // This API models the connector as a bare ID.
        $sdkConnectorConfiguration->setConnector(31);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setSpaceViewId(7);
        $sdkTransaction->setLanguage('de-CH');
        $sdkTransaction->setPaymentConnectorConfiguration($sdkConnectorConfiguration);

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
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

        $this->sdkTransactionService->method('read')->willReturn($sdkTransaction);

        $this->assertSame('de-CH', $this->gateway->find(123, 456)->language);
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

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkTransaction);

        $transaction = $this->gateway->find($spaceId, $transactionId);

        $this->assertSame(10.00, $transaction->lineItems[0]->discountIncludingTax);
    }

    public function testFindMapsMetaData(): void
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(456);
        $sdkTransaction->setLinkedSpaceId(123);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setMetaData(['shopPaymentMethodId' => '6001', 'source' => 'checkout']);

        $this->sdkTransactionService->method('read')->willReturn($sdkTransaction);

        $transaction = $this->gateway->find(123, 456);

        $this->assertSame(['shopPaymentMethodId' => '6001', 'source' => 'checkout'], $transaction->metaData);
    }

    public function testFindMapsMissingMetaDataToAnEmptyArray(): void
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(456);
        $sdkTransaction->setLinkedSpaceId(123);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);

        $this->sdkTransactionService->method('read')->willReturn($sdkTransaction);

        $this->assertSame([], $this->gateway->find(123, 456)->metaData);
    }

    /**
     * Verifies that a payment connector configuration without an embedded payment
     * method configuration still yields a snapshot, with the unavailable fields null.
     */
    public function testFindMapsPartialPaymentConnectorConfiguration(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $sdkConnectorConfiguration = new SdkPaymentConnectorConfiguration();
        $sdkConnectorConfiguration->setConnector(31);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::AUTHORIZED);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setLanguage('en-US');
        $sdkTransaction->setPaymentConnectorConfiguration($sdkConnectorConfiguration);

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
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

    public function testFindReturnsNullOn404ApiException(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
            ->willThrowException(new ApiException('Not Found', 404));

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

    public function testFindReturnsNullWhenApiAnswersWithEmptyModel(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        // The V1 API answers unknown IDs with an empty model rather than a 404.
        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
            ->willReturn(new SdkTransaction());

        $this->logger->expects($this->once())
            ->method('debug')
            ->with($this->stringContains('Transaction not found'));
        $this->logger->expects($this->never())->method('error');

        $this->assertNull($this->gateway->find($spaceId, $transactionId));
    }

    public function testFindWrapsApiExceptionOn500(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $this->sdkTransactionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $transactionId)
            ->willThrowException(new ApiException('Internal Server Error', 500));

        $this->logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Gateway: Failed to find transaction'));

        $this->expectException(TransactionException::class);
        $this->gateway->find($spaceId, $transactionId);
    }

    public function testSearchAllowsTwoFiltersOnOneFieldForARange(): void
    {
        $query = $this->captureTransactionSearch(new TransactionSearchCriteria(filters: [
            new SearchFilter('createdOn', SearchOperator::GREATER_THAN_OR_EQUAL, new \DateTimeImmutable('2026-01-01T00:00:00Z')),
            new SearchFilter('createdOn', SearchOperator::LESS_THAN, new \DateTimeImmutable('2026-02-01T00:00:00Z')),
        ]));

        $children = $query->getFilter()->getChildren();
        $this->assertCount(2, $children);
        $this->assertSame(['createdOn', 'createdOn'], array_map(static fn ($leaf) => $leaf->getFieldName(), $children));
        $this->assertSame(
            [SdkCriteriaOperator::GREATER_THAN_OR_EQUAL, SdkCriteriaOperator::LESS_THAN],
            array_map(static fn ($leaf) => $leaf->getOperator(), $children),
        );
        $this->assertSame(
            ['2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00'],
            array_map(static fn ($leaf) => $leaf->getValue(), $children),
        );
    }

    public function testSearchForAMerchantReferenceCreatedAfterADateSendsBothConditionsAnded(): void
    {
        $since = new \DateTimeImmutable('2026-09-03T00:00:00+02:00');
        $query = $this->captureTransactionSearch(new TransactionSearchCriteria(
            limit: 5,
            filters: [
                'merchantReference' => '10000123',
                new SearchFilter('createdOn', SearchOperator::GREATER_THAN, $since),
            ],
        ));

        $root = $query->getFilter();
        $this->assertSame(SdkEntityQueryFilterType::_AND, $root->getType());
        [$reference, $created] = $root->getChildren();

        $this->assertSame(SdkEntityQueryFilterType::LEAF, $reference->getType());
        $this->assertSame('merchantReference', $reference->getFieldName());
        $this->assertSame(SdkCriteriaOperator::EQUALS, $reference->getOperator());
        $this->assertSame('10000123', $reference->getValue());

        $this->assertSame(SdkEntityQueryFilterType::LEAF, $created->getType());
        $this->assertSame('createdOn', $created->getFieldName());
        $this->assertSame(SdkCriteriaOperator::GREATER_THAN, $created->getOperator());
        $this->assertSame('2026-09-03T00:00:00+02:00', $created->getValue());

        $this->assertSame(5, $query->getNumberOfEntities());
    }

    public function testSearchRejectsAListEntryThatIsNotASearchFilter(): void
    {
        $this->sdkTransactionService->expects($this->never())->method('search');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Search filter #0 is neither a SearchFilter nor keyed by a field name.');

        $this->gateway->search(1, new TransactionSearchCriteria(filters: ['FULFILL']));
    }

    public function testSearchSendsASingleFilterWithoutAnAndWrapper(): void
    {
        $query = $this->captureTransactionSearch(new TransactionSearchCriteria(filters: ['state' => 'FULFILL']));

        $filter = $query->getFilter();
        $this->assertSame(SdkEntityQueryFilterType::LEAF, $filter->getType());
        $this->assertSame('state', $filter->getFieldName());
        $this->assertSame(SdkCriteriaOperator::EQUALS, $filter->getOperator());
    }

    public function testSearchSendsNoValueForIsNull(): void
    {
        $query = $this->captureTransactionSearch(new TransactionSearchCriteria(filters: [
            new SearchFilter('completedOn', SearchOperator::IS_NULL),
        ]));

        $filter = $query->getFilter();
        $this->assertSame(SdkCriteriaOperator::IS_NULL, $filter->getOperator());
        $this->assertNull($filter->getValue());
    }

    public function testSearchTurnsKeyValueEntriesIntoEqualityConditions(): void
    {
        $query = $this->captureTransactionSearch(new TransactionSearchCriteria(filters: [
            'state' => 'FULFILL',
            'customerId' => 'C-1',
        ]));

        $children = $query->getFilter()->getChildren();
        $this->assertSame(SdkEntityQueryFilterType::_AND, $query->getFilter()->getType());
        $this->assertSame([SdkCriteriaOperator::EQUALS, SdkCriteriaOperator::EQUALS], array_map(static fn ($leaf) => $leaf->getOperator(), $children));
        $this->assertSame(['FULFILL', 'C-1'], array_map(static fn ($leaf) => $leaf->getValue(), $children));
    }

    public function testSearchWithoutFiltersSendsNoFilterAndKeepsSorting(): void
    {
        $query = $this->captureTransactionSearch(new TransactionSearchCriteria(sortField: 'createdOn', sortOrder: 'ASC'));

        $this->assertNull($query->getFilter());
        $this->assertSame('createdOn', $query->getOrderBys()[0]->getFieldName());
        $this->assertSame(SdkEntityQueryOrderByType::ASC, $query->getOrderBys()[0]->getSorting());
    }

    public function testUpdateDoesNotMarkGenericFailureAsRetryable(): void
    {
        $this->sdkTransactionService->method('update')
            ->willThrowException(new \RuntimeException('Something else went wrong.'));

        try {
            $this->gateway->update($this->readTransaction(456, 1), $this->buildMinimalContext());
            $this->fail('Expected a TransactionException to be thrown.');
        } catch (TransactionException $e) {
            $this->assertFalse($e->isRetryable());
        }
    }

    #[DataProvider('missingCustomerIdProvider')]
    public function testUpdateLeavesCustomerIdUnsetWithoutOne(?string $customerId): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = $customerId;

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
                $this->equalTo(123),
                $this->callback(fn ($pending) => $pending->getCustomerId() === null),
            )
            ->willReturn($this->buildPendingSdkTransaction(456, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    public function testUpdateLineItemsMapsAFailedChange(): void
    {
        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Declined by the issuer']);
        $sdkVersion = $this->sdkLineItemVersion(SdkTransactionLineItemVersionState::FAILED);
        $sdkVersion->setFailureReason($failureReason);
        $this->sdkLineItemVersionService->method('create')->willReturn($sdkVersion);

        $version = $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));

        $this->assertSame(LineItemVersionState::FAILED, $version->state);
        $this->assertSame('Declined by the issuer', $version->failureReason?->localize('en-US'));
    }

    public function testUpdateLineItemsSendsTheNewListAndReturnsTheChange(): void
    {
        $this->sdkLineItemVersionService->expects($this->once())
            ->method('create')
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
        $this->sdkLineItemVersionService->method('create')->willReturnCallback(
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
        $this->sdkLineItemVersionService->method('create')->willThrowException(new \RuntimeException('Total too high'));

        $this->expectException(TransactionException::class);

        $this->gateway->updateLineItems(1, 456, new LineItemCollection($this->shirt()));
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

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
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
        $sdkTx->setId(788);
        $sdkTx->setLinkedSpaceId(123);
        $sdkTx->setVersion(2);
        $sdkTx->setState(SdkTransactionState::PENDING);

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
                $this->equalTo(123),
                $this->callback(function ($pending) {
                    return $pending->getMetaData() === ['orderSource' => 'web']
                        && $pending->getAllowedPaymentMethodConfigurations() === [111, 222];
                }),
            )
            ->willReturn($sdkTx);

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    public function testUpdateMarksConnectionExceptionAsRetryable(): void
    {
        $this->sdkTransactionService->method('update')
            ->willThrowException(new ConnectionException());

        try {
            $this->gateway->update($this->readTransaction(456, 1), $this->buildMinimalContext());
            $this->fail('Expected a TransactionException to be thrown.');
        } catch (TransactionException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertFalse($e->isConflict(), 'A lost connection is not a conflict.');
        }
    }

    public function testUpdateMarksVersionConflictAsRetryable(): void
    {
        $this->sdkTransactionService->method('update')
            ->willThrowException(new VersioningException('/transaction/update'));

        try {
            $this->gateway->update($this->readTransaction(456, 1), $this->buildMinimalContext());
            $this->fail('Expected a TransactionException to be thrown.');
        } catch (TransactionException $e) {
            $this->assertTrue($e->isRetryable());
            $this->assertTrue($e->isConflict());
        }
    }

    public function testUpdateSendsCustomerIdWhenSet(): void
    {
        $context = $this->buildMinimalContext();
        $context->customerId = 'CUST-1';

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
                $this->equalTo(123),
                $this->callback(fn ($pending) => $pending->getCustomerId() === 'CUST-1'),
            )
            ->willReturn($this->buildPendingSdkTransaction(456, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * update() applies the same rule as create(): a shipping name alone
     * does not pull in the billing company.
     */
    public function testUpdateTransactionDoesNotInheritBillingCompanyWhenOnlyShippingNameIsSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionPending $pending) {
                    $shipping = $pending->getShippingAddress();
                    return $shipping->getFamilyName() === 'Shipper'
                        && $shipping->getOrganizationName() === null;
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(788, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * update() must fall back to the billing identity for the shipping
     * address when neither shipping detail is set.
     */
    public function testUpdateTransactionFallsBackToBillingIdentityForShippingAddressWhenNotSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionPending $pending) {
                    $shipping = $pending->getShippingAddress();
                    return $shipping->getFamilyName() === 'Biller'
                        && $shipping->getOrganizationName() === 'Billing Co';
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(785, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }

    /**
     * update() must use the shipping recipient's identity for the shipping
     * address, mirroring create().
     */
    public function testUpdateTransactionUsesShippingSpecificIdentityForShippingAddressWhenSet(): void
    {
        $context = $this->buildContextWithBillingIdentityAndShippingAddress();
        $context->shippingPersonalDetails = new PersonalDetails(familyName: 'Shipper', givenName: 'Sam');
        $context->shippingCompanyDetails = new CompanyDetails(organizationName: 'Shipping Co');

        $this->sdkTransactionService->expects($this->once())
            ->method('update')
            ->with(
                $this->equalTo(123),
                $this->callback(function (SdkTransactionPending $pending) {
                    $billing = $pending->getBillingAddress();
                    $shipping = $pending->getShippingAddress();
                    return $billing->getFamilyName() === 'Biller'
                        && $billing->getOrganizationName() === 'Billing Co'
                        && $shipping->getFamilyName() === 'Shipper'
                        && $shipping->getOrganizationName() === 'Shipping Co';
                }),
            )
            ->willReturn($this->buildPendingSdkTransaction(784, 2));

        $this->gateway->update($this->readTransaction(456, 1), $context);
    }
}
