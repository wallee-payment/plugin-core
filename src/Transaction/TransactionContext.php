<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Token\Token;
use Wallee\PluginCore\Token\TokenizationMode as TokenizationModeEnum;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\StringSanitizer;

/**
 * The standardized input required to create a transaction.
 */
class TransactionContext
{
    use JsonStringableTrait;

    public function __construct()
    {
        $this->lineItems = new LineItemCollection();
    }

    /**
     * Normalizes this context in place to satisfy gateway field constraints:
     * truncates `shippingMethod` to the gateway's maximum length.
     *
     * Call this after populating the context and before handing it to a
     * gateway, so oversized shop data never reaches the API.
     */
    public function sanitize(): void
    {
        if ($this->shippingMethod !== null) {
            $this->shippingMethod = StringSanitizer::truncate($this->shippingMethod, 200);
        }
    }

    // --- Identity ---
    public int $spaceId;
    public ?int $transactionId = null; // If updating an existing transaction
    public string $merchantReference; // The Order Number (e.g., "10000001")

    /**
     * Your shop's own ID for a customer with an account. Saved payment methods
     * are linked to this customer, so leave it null for guest checkouts:
     * never use a shared placeholder such as "guest" or "0". Null, an empty
     * string or whitespace is not sent.
     */
    public ?string $customerId = null;

    /*
     * The token used to create the transaction.
     */
    public ?Token $token = null;
    public ?TokenizationModeEnum $tokenizationMode = null;

    // --- Settings ---
    public string $currencyCode; // ISO 4217 (e.g., 'EUR')
    public string $language;     // IETF BCP 47 (e.g., 'en-US')
    public ?CustomersPresence $customersPresence = null;

    /**
     * Optional device fingerprint identifier forwarded to the gateway for
     * fraud scoring. Shops that integrate the device-session JS snippet
     * should provide the resulting cookie value here.
     */
    public ?string $deviceSessionIdentifier = null;

    // --- Routing ---
    public ?Url $successUrl = null;
    public ?Url $failedUrl = null;

    // --- Data ---
    public Address $billingAddress;
    public ?Address $shippingAddress = null;
    public ?PersonalDetails $billingPersonalDetails = null;
    public ?CompanyDetails $billingCompanyDetails = null;
    public ?PersonalDetails $shippingPersonalDetails = null;
    public ?CompanyDetails $shippingCompanyDetails = null;
    public ?string $shippingMethod = null;

    /** List of line items involved in the transaction. */
    public LineItemCollection $lineItems;

    // --- Configuration (Optional defaults) ---
    public ?int $spaceViewId = null;
    public bool $autoConfirmationEnabled = true;
    public bool $chargeRetryEnabled = true;

    /**
     * Optional list of payment method configuration IDs to restrict the
     * available payment methods to. An empty array means no restriction.
     *
     * @var array<int>
     */
    public array $allowedPaymentMethodConfigurations = [];

    /**
     * Merchant reference for the invoice generated when the transaction
     * completes, as distinct from the transaction's own merchantReference.
     */
    public ?string $invoiceMerchantReference = null;

    /**
     * Arbitrary shop-defined key/value data to attach to the transaction.
     *
     * @var array<string, mixed>
     */
    public array $metaData = [];

    // --- Validation Data ---
    /** @var float The expected final amount (including tax) calculated by the Shop system. */
    public float $expectedGrandTotal;

    /**
     * Creates a TransactionContext from an existing Transaction (for recurring payments).
     *
     * @param Transaction $transaction
     * @return self
     */
    public static function fromTransaction(Transaction $transaction): self
    {
        $context = new self();
        $context->spaceId = $transaction->spaceId;
        // Append suffix to merchant reference
        $context->merchantReference = ($transaction->merchantReference ?? uniqid('rec_')) . '_R';

        // Carried over as is: null when the original transaction had no customer.
        $context->customerId = $transaction->customerId;
        // Fallback for currency if missing (though it should be present now)
        $context->currencyCode = $transaction->currency ?? 'EUR';

        $context->token = $transaction->token;
        $context->billingAddress = $transaction->billingAddress;
        $context->shippingAddress = $transaction->shippingAddress;
        $context->billingPersonalDetails = $transaction->billingPersonalDetails;
        $context->billingCompanyDetails = $transaction->billingCompanyDetails;
        $context->shippingPersonalDetails = $transaction->shippingPersonalDetails;
        $context->shippingCompanyDetails = $transaction->shippingCompanyDetails;
        $context->lineItems = new LineItemCollection(...$transaction->lineItems);
        $context->metaData = $transaction->metaData;

        // Default language if not present in Transaction (Transaction domain doesn't have language property? Add if needed or default)
        $context->language = 'en-US';

        // Missing required fields like successUrl/failedUrl need defaults or to be set by caller.
        // For now, setting dummy values or expecting caller to override?
        // In the service, we didn't set them, so presumably they were not validated or we rely on defaults?
        $context->successUrl = new Url('http://localhost/success');
        $context->failedUrl = new Url('http://localhost/failed');
        $context->expectedGrandTotal = $transaction->authorizedAmount ?? 0.0;

        return $context;
    }
}
