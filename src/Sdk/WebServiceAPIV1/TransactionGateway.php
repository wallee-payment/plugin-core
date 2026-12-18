<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV1;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemAttribute;
use Wallee\PluginCore\LineItem\LineItemAttributeCollection;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethodCollection;
use Wallee\PluginCore\Sdk\PaymentMethodMapperTrait;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\TransactionMapperTrait;
use Wallee\PluginCore\Settings\IntegrationMode as IntegrationModeEnum;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\CacheAwareTrait;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\LineItemVersion\State as LineItemVersionState;
use Wallee\PluginCore\Transaction\LineItemVersion\TransactionLineItemVersion;
use Wallee\PluginCore\Transaction\PaymentUrl;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionCollection;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionGatewayInterface;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\AddressCreate as SdkAddressCreate;
use Wallee\Sdk\Model\LineItemAttributeCreate as SdkLineItemAttributeCreate;
use Wallee\Sdk\Model\LineItemCreate as SdkLineItemCreate;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\TaxCreate as SdkTaxCreate;
use Wallee\Sdk\Model\TransactionCreate as SdkTransactionCreate;
use Wallee\Sdk\Model\TransactionLineItemVersionCreate as SdkTransactionLineItemVersionCreate;
use Wallee\Sdk\Model\TransactionPending as SdkTransactionPending;
use Wallee\Sdk\Service\TransactionIframeService as SdkTransactionIframeService;
use Wallee\Sdk\Service\TransactionLightboxService as SdkTransactionLightboxService;
use Wallee\Sdk\Service\TransactionLineItemVersionService as SdkTransactionLineItemVersionService;
use Wallee\Sdk\Service\TransactionPaymentPageService as SdkTransactionPaymentPageService;
use Wallee\Sdk\Service\TransactionService as SdkTransactionService;
use Wallee\Sdk\VersioningException;

#[LogContext(domain: 'transaction', subdomain: 'checkout')]
class TransactionGateway implements TransactionGatewayInterface
{
    use CacheAwareTrait;
    use DomainLoggerTrait;
    use PaymentMethodMapperTrait;
    use RequestHeaderAwareTrait;
    use TransactionMapperTrait;

    /**
     * How long, in seconds, the fingerprint of the data last sent is cached.
     */
    private const SENT_DATA_CACHE_TTL = 3600;

    public function __construct(
        private SdkProvider $sdkProvider,
        LoggerInterface $logger,
        private readonly Settings $settings,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Explicitly confirms a transaction on the server side.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The confirmed transaction.
     * @throws TransactionException If the confirmation fails.
     */
    public function confirm(int $spaceId, int $transactionId): Transaction
    {
        $this->logger->debug("Gateway: Confirming transaction via server-to-server call.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            // Read the current transaction to obtain the version required for
            // optimistic locking on the confirmation call.
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionService::class)->read($spaceId, $transactionId);

            $sdkTransactionPending = new SdkTransactionPending();
            $sdkTransactionPending->setId($transactionId);
            $sdkTransactionPending->setVersion($sdkTransaction->getVersion());

            $sdkConfirmed = $this->sdkProvider->getService(SdkTransactionService::class)->confirm($spaceId, $sdkTransactionPending);
            $this->logger->debug("Gateway: Transaction confirmed successfully.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'state' => (string)$sdkConfirmed->getState(),
            ]);

            return $this->mapToTransaction($sdkConfirmed);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to confirm transaction.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'confirm',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to confirm the transaction.',
            );
        }
    }

    /**
     * Creates a new transaction.
     *
     * @param TransactionContext $context The transaction context.
     * @return Transaction The created transaction.
     * @throws TransactionException If the transaction creation fails.
     */
    public function create(TransactionContext $context): Transaction
    {
        $this->logger->debug("Gateway: Preparing to CREATE transaction.", [
            'merchantRef' => $context->merchantReference,
            'spaceId' => $context->spaceId,
        ]);

        $context->sanitize();

        $sdkBillingAddress = $this->mapAddress($context->billingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails);
        $sdkShippingAddress = $context->shippingAddress
            ? $this->mapShippingAddress($context->shippingAddress, $context)
            : $sdkBillingAddress;

        $sdkLineItems = array_map([$this, 'mapLineItem'], $context->lineItems->all());

        $sdkTransactionCreate = new SdkTransactionCreate();
        $sdkTransactionCreate->setBillingAddress($sdkBillingAddress);
        $sdkTransactionCreate->setShippingAddress($sdkShippingAddress);
        $sdkTransactionCreate->setLineItems($sdkLineItems);

        $sdkTransactionCreate->setCurrency($context->currencyCode->value);
        $sdkTransactionCreate->setLanguage($context->language);
        $sdkTransactionCreate->setCustomerEmailAddress($context->billingPersonalDetails?->emailAddress);
        $customerId = $this->customerIdToSend($context);
        if ($customerId !== null) {
            $sdkTransactionCreate->setCustomerId($customerId);
        }
        $sdkTransactionCreate->setMerchantReference($context->merchantReference);
        if ($context->invoiceMerchantReference !== null) {
            $sdkTransactionCreate->setInvoiceMerchantReference($context->invoiceMerchantReference);
        }
        if (!empty($context->metaData)) {
            $sdkTransactionCreate->setMetaData($context->metaData);
        }
        if (!empty($context->allowedPaymentMethodConfigurations)) {
            $sdkTransactionCreate->setAllowedPaymentMethodConfigurations($context->allowedPaymentMethodConfigurations);
        }

        if ($context->successUrl !== null) {
            $sdkTransactionCreate->setSuccessUrl($context->successUrl->value);
        }
        if ($context->failedUrl !== null) {
            $sdkTransactionCreate->setFailedUrl($context->failedUrl->value);
        }
        $sdkTransactionCreate->setAutoConfirmationEnabled($context->autoConfirmationEnabled);
        $sdkTransactionCreate->setChargeRetryEnabled($context->chargeRetryEnabled);

        if ($context->spaceViewId !== null) {
            $sdkTransactionCreate->setSpaceViewId($context->spaceViewId);
        }

        if ($context->customersPresence !== null) {
            $sdkTransactionCreate->setCustomersPresence($context->customersPresence->value);
        }

        if ($context->deviceSessionIdentifier !== null) {
            $sdkTransactionCreate->setDeviceSessionIdentifier($context->deviceSessionIdentifier);
        }

        if ($context->token) {
            $sdkTransactionCreate->setToken($context->token->id);
        }

        if ($context->tokenizationMode) {
            $sdkTransactionCreate->setTokenizationMode($context->tokenizationMode->value);
        }

        if ($context->shippingMethod) {
            $sdkTransactionCreate->setShippingMethod($context->shippingMethod);
        }

        // Taken as an update of the same context, so a first update that changes nothing is skipped.
        $fingerprint = self::fingerprint($this->mapToPending($context));

        try {
            $this->logger->debug("Gateway: Sending CREATE request to SDK.");
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionService::class)->create($context->spaceId, $sdkTransactionCreate);
            $this->logger->debug("Gateway: Transaction created successfully.", ['id' => $sdkTransaction->getId()]);

            $transaction = $this->mapToTransaction($sdkTransaction);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to create transaction.", ['exception' => $e]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'create',
                ['spaceId' => $context->spaceId],
                'Unable to create transaction.',
            );
        }

        $this->rememberSentData($context->spaceId, $transaction, $fingerprint);

        return $transaction;
    }

    /**
     * Maps a domain LineItem to an SDK LineItemCreate.
     *
     * @param LineItem $source The source line item.
     * @return SdkLineItemCreate The SDK line item.
     */
    /**
     * The customer ID to send, or null when there is none: an empty or
     * whitespace-only value must never become a customer shared by guests.
     */
    private function customerIdToSend(TransactionContext $context): ?string
    {
        $customerId = trim($context->customerId ?? '');

        return $customerId === '' ? null : $customerId;
    }

    /**
     * Finds a transaction by ID.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction|null The transaction, or null if not found.
     */
    public function find(int $spaceId, int $transactionId): ?Transaction
    {
        try {
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionService::class)->read($spaceId, $transactionId);

            // The V1 API returns an empty model instead of a 404 for unknown IDs.
            if ($sdkTransaction->getId() === null) {
                $this->logger->debug(
                    'Gateway: Transaction not found.',
                    [
                        'spaceId' => $spaceId,
                        'transactionId' => $transactionId,
                    ],
                );
                return null;
            }

            return $this->mapToTransaction($sdkTransaction);
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->getCode() === 404) {
                $this->logger->debug(
                    'Gateway: Transaction not found.',
                    [
                        'spaceId' => $spaceId,
                        'transactionId' => $transactionId,
                    ],
                );
                return null;
            }

            $this->logger->error(
                'Gateway: Failed to find transaction.',
                [
                    'errorMessage' => $e->getMessage(),
                    'exception' => $e,
                    'spaceId' => $spaceId,
                    'transactionId' => $transactionId,
                ],
            );
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'read',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to read the transaction.',
            );
        }
    }

    /**
     * Identifies the data of an update. Take it before setting the transaction's ID and
     * version, which are not part of the data.
     */
    private static function fingerprint(SdkTransactionPending $data): string
    {
        return hash('sha256', serialize($data));
    }

    /**
     * Gets a transaction by ID and throws if failed.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The transaction.
     * @throws \Exception If the transaction cannot be read.
     */
    public function get(int $spaceId, int $transactionId): Transaction
    {
        $this->logger->debug("Gateway: Reading transaction.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionService::class)->read($spaceId, $transactionId);
            $result = $this->mapToTransaction($sdkTransaction);

            $this->logger->debug("Gateway: Transaction read.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'state' => $result->state->value,
            ]);

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to read transaction.", ['exception' => $e]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'read',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to read the transaction.',
            );
        }
    }

    /**
     * Gets available payment methods for a transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return PaymentMethodCollection The available payment methods.
     */
    public function getAvailablePaymentMethods(int $spaceId, int $transactionId): PaymentMethodCollection
    {
        $mode = $this->settings->getIntegrationMode()->value;
        $this->logger->debug("Gateway: Fetching payment methods.", [
            'mode' => $mode,
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkResults = $this->sdkProvider->getService(SdkTransactionService::class)->fetchPaymentMethods($spaceId, $transactionId, $mode);
            return new PaymentMethodCollection(...array_map([$this, 'mapToPaymentMethod'], $sdkResults));
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to fetch payment methods.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'fetchPaymentMethods',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to fetch the available payment methods.',
            );
        }
    }

    /**
     * Gets the payment URL for a transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return PaymentUrl The payment URL value object.
     */
    public function getPaymentUrl(int $spaceId, int $transactionId): PaymentUrl
    {
        $mode = $this->settings->getIntegrationMode();
        $this->logger->debug("Gateway: Fetching payment URL.", [
            'mode' => $mode->value,
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            $url = match ($mode) {
                IntegrationModeEnum::PAYMENT_PAGE => $this->sdkProvider
                    ->getService(SdkTransactionPaymentPageService::class)
                    ->paymentPageUrl($spaceId, $transactionId),

                IntegrationModeEnum::IFRAME => $this->sdkProvider
                    ->getService(SdkTransactionIframeService::class)
                    ->javascriptUrl($spaceId, $transactionId),

                IntegrationModeEnum::LIGHTBOX => $this->sdkProvider
                    ->getService(SdkTransactionLightboxService::class)
                    ->javascriptUrl($spaceId, $transactionId),
            };

            return new PaymentUrl($url);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to fetch payment URL.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'paymentPageUrl',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to fetch the payment URL.',
            );
        }
    }

    /**
     * Maps the domain Address plus the customer's identity data onto the flat
     * SDK AddressCreate payload expected by the legacy API.
     *
     * @param Address $source The source address (geographic data).
     * @param PersonalDetails|null $personalDetails The customer's personal identity data.
     * @param CompanyDetails|null $companyDetails The customer's corporate identity data.
     * @return SdkAddressCreate The SDK address.
     */
    private function mapAddress(
        Address $source,
        ?PersonalDetails $personalDetails,
        ?CompanyDetails $companyDetails,
    ): SdkAddressCreate {
        $source->sanitize();

        $sdkAddressCreate = new SdkAddressCreate();

        $sdkAddressCreate->setCity($source->city);
        $sdkAddressCreate->setCountry($source->country);
        $sdkAddressCreate->setDependentLocality($source->dependentLocality);
        $sdkAddressCreate->setPhoneNumber($source->phoneNumber);
        $sdkAddressCreate->setPostalState($source->postalState);
        $sdkAddressCreate->setPostcode($source->postcode);
        $sdkAddressCreate->setSortingCode($source->sortingCode);
        $sdkAddressCreate->setStreet($source->street);

        $sdkAddressCreate->setDateOfBirth($personalDetails?->dateOfBirth ? \DateTime::createFromImmutable($personalDetails->dateOfBirth) : null);
        $sdkAddressCreate->setEmailAddress($personalDetails?->emailAddress);
        $sdkAddressCreate->setFamilyName($personalDetails?->familyName);
        if ($personalDetails?->gender !== null) {
            $sdkAddressCreate->setGender($personalDetails->gender->value);
        }
        $sdkAddressCreate->setGivenName($personalDetails?->givenName);
        $sdkAddressCreate->setMobilePhoneNumber($personalDetails?->mobilePhoneNumber);
        $sdkAddressCreate->setSalutation($personalDetails?->salutation);
        $sdkAddressCreate->setSocialSecurityNumber($personalDetails?->socialSecurityNumber);

        $sdkAddressCreate->setCommercialRegisterNumber($companyDetails?->commercialRegisterNumber);
        $sdkAddressCreate->setOrganizationName($companyDetails?->organizationName);
        $sdkAddressCreate->setSalesTaxNumber($companyDetails?->salesTaxNumber);

        return $sdkAddressCreate;
    }

    private function mapLineItem(LineItem $source): SdkLineItemCreate
    {
        $source->sanitize();

        $sdkLineItemCreate = new SdkLineItemCreate();
        $sdkLineItemCreate->setUniqueId($source->uniqueId);
        $sdkLineItemCreate->setSku($source->sku);
        $sdkLineItemCreate->setName($source->name);
        $sdkLineItemCreate->setQuantity($source->quantity);
        $sdkLineItemCreate->setAmountIncludingTax($source->amountIncludingTax);
        $sdkLineItemCreate->setShippingRequired($source->shippingRequired);

        if ($source->attributes !== null && !$source->attributes->isEmpty()) {
            $sdkLineItemCreate->setAttributes($this->mapLineItemAttributes($source->attributes));
        }

        if ($source->discountIncludingTax !== null) {
            $sdkLineItemCreate->setDiscountIncludingTax($source->discountIncludingTax);
        }

        $sdkLineItemCreate->setType(match ($source->type) {
            LineItem::TYPE_DISCOUNT => SdkLineItemType::DISCOUNT,
            LineItem::TYPE_SHIPPING => SdkLineItemType::SHIPPING,
            LineItem::TYPE_FEE => SdkLineItemType::FEE,
            default => SdkLineItemType::PRODUCT,
        });

        if (!empty($source->getTaxes())) {
            $taxes = [];
            foreach ($source->getTaxes() as $taxDto) {
                $taxes[] = $this->mapTax($taxDto);
            }
            $sdkLineItemCreate->setTaxes($taxes);
        }
        return $sdkLineItemCreate;
    }

    /**
     * Maps the domain line item attributes onto the SDK structure expected by
     * `LineItemCreate::setAttributes()` — a map of {@see LineItemAttribute::$id}
     * to {@see SdkLineItemAttributeCreate} with explicit label and value.
     *
     * @param LineItemAttributeCollection $sourceAttributes
     * @return array<string, SdkLineItemAttributeCreate>
     */
    private function mapLineItemAttributes(LineItemAttributeCollection $sourceAttributes): array
    {
        $result = [];
        foreach ($sourceAttributes as $attribute) {
            $sdkAttribute = new SdkLineItemAttributeCreate();
            $sdkAttribute->setLabel($attribute->label);
            $sdkAttribute->setValue($attribute->value);
            $result[$attribute->id] = $sdkAttribute;
        }
        return $result;
    }

    /**
     * Maps the shipping address with the shipping recipient's identity.
     *
     * The shipping identity is taken as a whole: when either shipping detail is
     * set, both shipping details are used (a missing one stays empty). Only when
     * neither is set does the shipping address carry the billing contact's
     * details. This keeps a private recipient from inheriting the billing
     * company, and vice versa.
     *
     * @param Address $shippingAddress The shipping address (geographic data).
     * @param TransactionContext $context The context holding both identities.
     * @return SdkAddressCreate The SDK address.
     */
    private function mapShippingAddress(Address $shippingAddress, TransactionContext $context): SdkAddressCreate
    {
        $hasShippingIdentity = $context->shippingPersonalDetails !== null
            || $context->shippingCompanyDetails !== null;

        return $hasShippingIdentity
            ? $this->mapAddress($shippingAddress, $context->shippingPersonalDetails, $context->shippingCompanyDetails)
            : $this->mapAddress($shippingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails);
    }

    /**
     * Maps a domain Tax to an SDK TaxCreate.
     *
     * @param Tax $source The source tax.
     * @return SdkTaxCreate The SDK tax.
     */
    private function mapTax(Tax $source): SdkTaxCreate
    {
        $sdkTaxCreate = new SdkTaxCreate();
        $sdkTaxCreate->setTitle($source->title);
        $sdkTaxCreate->setRate($source->rate);
        return $sdkTaxCreate;
    }

    /**
     * Maps the context to the data of an update, without the transaction's ID and version.
     */
    private function mapToPending(TransactionContext $context): SdkTransactionPending
    {
        $sdkTransactionPending = new SdkTransactionPending();
        $sdkTransactionPending->setBillingAddress($this->mapAddress($context->billingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails));
        $sdkTransactionPending->setShippingAddress($context->shippingAddress ? $this->mapShippingAddress($context->shippingAddress, $context) : null);
        $sdkTransactionPending->setLineItems(array_map([$this, 'mapLineItem'], $context->lineItems->all()));
        $sdkTransactionPending->setCurrency($context->currencyCode->value);
        $sdkTransactionPending->setLanguage($context->language);
        $sdkTransactionPending->setCustomerEmailAddress($context->billingPersonalDetails?->emailAddress);
        $customerId = $this->customerIdToSend($context);
        if ($customerId !== null) {
            $sdkTransactionPending->setCustomerId($customerId);
        }
        $sdkTransactionPending->setMerchantReference($context->merchantReference);
        if ($context->invoiceMerchantReference !== null) {
            $sdkTransactionPending->setInvoiceMerchantReference($context->invoiceMerchantReference);
        }
        if (!empty($context->metaData)) {
            $sdkTransactionPending->setMetaData($context->metaData);
        }
        if (!empty($context->allowedPaymentMethodConfigurations)) {
            $sdkTransactionPending->setAllowedPaymentMethodConfigurations($context->allowedPaymentMethodConfigurations);
        }
        if ($context->successUrl !== null) {
            $sdkTransactionPending->setSuccessUrl($context->successUrl->value);
        }
        if ($context->failedUrl !== null) {
            $sdkTransactionPending->setFailedUrl($context->failedUrl->value);
        }

        return $sdkTransactionPending;
    }

    /**
     * Caches the fingerprint of the data just sent, unless a parallel request already
     * cached one for a later version.
     */
    private function rememberSentData(int $spaceId, Transaction $transaction, string $fingerprint): void
    {
        $key = self::sentDataCacheKey($spaceId, $transaction->id);
        $sent = $this->recall($key);

        if (is_array($sent) && ($sent['version'] ?? 0) > $transaction->version) {
            return;
        }

        $this->store($key, ['fingerprint' => $fingerprint, 'version' => $transaction->version], self::SENT_DATA_CACHE_TTL);
    }

    /**
     * @inheritDoc
     */
    public function search(int $spaceId, TransactionSearchCriteria $criteria): TransactionCollection
    {
        $this->logger->debug("Gateway: Searching transactions.", ['spaceId' => $spaceId]);

        $query = EntityQueryBuilder::build(
            $criteria->limit,
            $criteria->sortField,
            $criteria->sortOrder,
            $criteria->filters,
        );

        try {
            $results = $this->sdkProvider->getService(SdkTransactionService::class)->search($spaceId, $query);
            return new TransactionCollection(...array_map([$this, 'mapToTransaction'], $results));
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to search transactions.", ['exception' => $e]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'search',
                ['spaceId' => $spaceId],
                'Unable to search transactions.',
            );
        }
    }

    /**
     * The cache key for the fingerprint of the data last sent for a transaction.
     */
    private static function sentDataCacheKey(int $spaceId, int $transactionId): string
    {
        return "wallee:transaction:sent_data:{$spaceId}:{$transactionId}";
    }

    /**
     * Updates an existing transaction, unless it was last sent exactly the same data.
     *
     * @param Transaction $transaction The transaction as just read.
     * @param TransactionContext $context The transaction context.
     * @return Transaction The updated transaction, or the given one if nothing was sent.
     * @throws TransactionException If the update fails.
     */
    public function update(Transaction $transaction, TransactionContext $context): Transaction
    {
        $sdkTransactionPending = $this->mapToPending($context);
        $fingerprint = self::fingerprint($sdkTransactionPending);

        if (!$context->orderPlaced && $this->wasLastSent($context->spaceId, $transaction, $fingerprint)) {
            $this->logger->debug("Gateway: Transaction data unchanged since it was last sent; skipping UPDATE.", ['id' => $transaction->id]);

            return $transaction;
        }

        $this->logger->debug("Gateway: Preparing to UPDATE transaction.", ['id' => $transaction->id]);

        $sdkTransactionPending->setId($transaction->id);
        $sdkTransactionPending->setVersion($transaction->version);

        // Dropped before sending: if the response is lost, it is unknown which data the
        // transaction holds, and the next update must be sent.
        $this->forget(self::sentDataCacheKey($context->spaceId, $transaction->id));

        try {
            $this->logger->debug("Gateway: Sending UPDATE request to SDK.");
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionService::class)->update($context->spaceId, $sdkTransactionPending);
            $this->logger->debug("Gateway: Transaction updated successfully.", ['state' => (string) $sdkTransaction->getState()]);

            $updated = $this->mapToTransaction($sdkTransaction);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to update transaction.", ['exception' => $e]);
            $exception = SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'update',
                ['spaceId' => $context->spaceId, 'transactionId' => $transaction->id],
                'Unable to update the transaction.',
            );

            // A version conflict means another process updated the transaction concurrently;
            // re-reading and retrying is expected to succeed. Connection failures are
            // retryable too, but are classified centrally in SdkProvider::wrapException()
            // and are not conflicts.
            if ($e instanceof VersioningException) {
                $exception->withConflict();
            }

            throw $exception;
        }

        $this->rememberSentData($context->spaceId, $updated, $fingerprint);

        return $updated;
    }

    /**
     * Replaces the line items of an AUTHORIZED transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @param LineItemCollection $lineItems The complete new list of line items.
     * @return TransactionLineItemVersion The resulting change, with its state.
     * @throws TransactionException If the API rejects the change or cannot be reached.
     */
    public function updateLineItems(int $spaceId, int $transactionId, LineItemCollection $lineItems): TransactionLineItemVersion
    {
        $sdkVersionCreate = new SdkTransactionLineItemVersionCreate();
        $sdkVersionCreate->setTransaction($transactionId);
        $sdkVersionCreate->setLineItems(array_map($this->mapLineItem(...), $lineItems->all()));
        // New for every call: for a known external ID the API returns the earlier version and
        // ignores the line items sent, so going back to an earlier list would change nothing.
        $sdkVersionCreate->setExternalId($transactionId . '-' . bin2hex(random_bytes(16)));

        try {
            $sdkVersion = $this->sdkProvider->getService(SdkTransactionLineItemVersionService::class)->create($spaceId, $sdkVersionCreate);

            $failureReason = $sdkVersion->getFailureReason();

            return new TransactionLineItemVersion(
                id: (int)$sdkVersion->getId(),
                linkedTransactionId: (int)$sdkVersion->getLinkedTransaction(),
                state: LineItemVersionState::from((string)$sdkVersion->getState()),
                amount: (float)$sdkVersion->getAmount(),
                failureReason: $failureReason !== null ? $this->mapSdkFailureReason($failureReason) : null,
            );
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to change the transaction's line items.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'create',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to change the line items.',
            );
        }
    }

    /**
     * Whether the transaction was last sent exactly this data.
     *
     * The version is not compared: showing the payment form raises it without changing
     * the data.
     */
    private function wasLastSent(int $spaceId, Transaction $transaction, string $fingerprint): bool
    {
        $sent = $this->recall(self::sentDataCacheKey($spaceId, $transaction->id));

        return is_array($sent) && ($sent['fingerprint'] ?? null) === $fingerprint;
    }
}
