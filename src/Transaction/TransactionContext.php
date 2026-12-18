<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\StringSanitizer;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Token\Token;
use Wallee\PluginCore\Token\TokenizationMode as TokenizationModeEnum;
use Wallee\PluginCore\Transaction\Exception\TransactionException;

/**
 * The standardized input required to create a transaction.
 */
class TransactionContext
{
    use JsonStringableTrait;

    /**
     * Optional list of payment method configuration IDs to restrict the
     * available payment methods to. An empty array means no restriction.
     *
     * @var array<int>
     */
    public array $allowedPaymentMethodConfigurations = [];

    /**
     * Whether the Wallee Portal confirms the transaction by itself, for example
     * as soon as the customer opens the payment page. Off by default, because only the shop
     * knows when the order is final; it confirms with {@see TransactionService::confirmTransaction()}.
     * Set it to true if your plugin should not confirm: that call is then not needed.
     * Only used when the transaction is created; an update does not change it.
     */
    public bool $autoConfirmationEnabled = false;

    // --- Data ---
    public Address $billingAddress;
    public ?CompanyDetails $billingCompanyDetails = null;
    public ?PersonalDetails $billingPersonalDetails = null;
    public bool $chargeRetryEnabled = true;

    // --- Settings ---
    public CurrencyCode $currencyCode;

    /**
     * Your shop's own ID for a customer with an account. Saved payment methods
     * are linked to this customer, so leave it null for guest checkouts:
     * never use a shared placeholder such as "guest" or "0". Null, an empty
     * string or whitespace is not sent.
     */
    public ?string $customerId = null;
    public ?CustomersPresence $customersPresence = null;

    /**
     * Optional device fingerprint identifier forwarded to the gateway for
     * fraud scoring. Shops that integrate the device-session JS snippet
     * should provide the resulting cookie value here.
     */
    public ?string $deviceSessionIdentifier = null;

    // --- Validation Data ---
    /** @var float The expected final amount (including tax) calculated by the Shop system. */
    public float $expectedGrandTotal;
    public ?Url $failedUrl = null;

    /**
     * Merchant reference for the invoice generated when the transaction
     * completes, as distinct from the transaction's own merchantReference.
     */
    public ?string $invoiceMerchantReference = null;
    public string $language;     // IETF BCP 47 (e.g., 'en-US')

    public LineItemCollection $lineItems;
    public string $merchantReference; // The Order Number (e.g., "10000001")

    /**
     * Arbitrary shop-defined key/value data to attach to the transaction.
     *
     * @var array<string, mixed>
     */
    public array $metaData = [];

    /**
     * Set to true on the context you send right before confirming the transaction, when
     * the customer places the order. This update is always sent, even if its data seems
     * unchanged. With privacy mode on, every other create and update carries each
     * address's country and no other personal data; this one carries the full data.
     */
    public bool $orderPlaced = false;
    public ?Address $shippingAddress = null;
    public ?CompanyDetails $shippingCompanyDetails = null;
    public ?string $shippingMethod = null;
    public ?PersonalDetails $shippingPersonalDetails = null;

    // --- Identity ---
    public int $spaceId;

    // --- Configuration (Optional defaults) ---
    public ?int $spaceViewId = null;

    // --- Routing ---
    public ?Url $successUrl = null;
    /**
     * The token used to create the transaction.
     */
    public ?Token $token = null;
    public ?TokenizationModeEnum $tokenizationMode = null;
    public ?int $transactionId = null; // If updating an existing transaction

    public function __construct()
    {
        $this->lineItems = new LineItemCollection();
    }

    /**
     * Creates a TransactionContext from an existing Transaction (for recurring payments).
     *
     * @param Transaction $transaction
     * @return self
     * @throws TransactionException If the transaction reports no currency.
     */
    public static function fromTransaction(Transaction $transaction): self
    {
        $context = new self();
        $context->spaceId = $transaction->spaceId;
        // Append suffix to merchant reference
        $context->merchantReference = ($transaction->merchantReference ?? uniqid('rec_')) . '_R';

        // Carried over as is: null when the original transaction had no customer.
        $context->customerId = $transaction->customerId;
        $context->currencyCode = $transaction->requireCurrency();

        $context->token = $transaction->token;
        $context->billingAddress = $transaction->billingAddress;
        $context->shippingAddress = $transaction->shippingAddress;
        $context->billingPersonalDetails = $transaction->billingPersonalDetails;
        $context->billingCompanyDetails = $transaction->billingCompanyDetails;
        $context->shippingPersonalDetails = $transaction->shippingPersonalDetails;
        $context->shippingCompanyDetails = $transaction->shippingCompanyDetails;
        $context->lineItems = new LineItemCollection(...$transaction->lineItems);
        $context->metaData = $transaction->metaData;

        // The customer's emails and documents for the renewal use the original's language.
        $context->language = $transaction->language ?? 'en-US';

        // Missing required fields like successUrl/failedUrl need defaults or to be set by caller.
        $context->successUrl = new Url('http://localhost/success');
        $context->failedUrl = new Url('http://localhost/failed');
        $context->expectedGrandTotal = $transaction->authorizedAmount ?? 0.0;

        return $context;
    }

    /**
     * Normalizes this context in place to satisfy gateway field constraints:
     * removes invisible characters and line breaks from `shippingMethod` and
     * truncates it to the gateway's maximum length.
     *
     * Called when the transaction is created, so shop data the API would
     * reject never reaches it.
     */
    public function sanitize(): void
    {
        $this->shippingMethod = StringSanitizer::clean($this->shippingMethod, 200);
    }
}
