<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * The standardized input required to create a refund.
 */
class RefundContext
{
    use JsonStringableTrait;

    /**
     * @param int $transactionId
     * @param float|null $amount The amount to refund. Required for an amount-only refund.
     *                         For a line-item refund, leave it null: the amount is computed from
     *                         the line items, and the refund reports the amount refunded in
     *                         {@see Refund::$amount}. When given, it must match the sum of the
     *                         line item reductions.
     * @param string $merchantReference
     * @param Type $type
     * @param RefundLineItemCollection $lineItems Optional list of line item reductions.
     *                         NOTE: {@see RefundLineItem::$unitPriceReduction} is the Unit Price Reduction per
     *                         remaining item, NOT the total reduction amount.
     *                         See docs/3-Post-Payment/Refund.md for calculation formula.
     * @param string|null $externalId Idempotency key; a generated one is sent when null.
     * @param bool $allowAmountOnlyFallback When the amount does not match the line items, refund the
     *                         amount without line items instead of rejecting the refund. Every
     *                         other check still applies first. Has no effect without an amount.
     */
    public function __construct(
        public readonly int $transactionId,
        public readonly ?float $amount,
        public readonly string $merchantReference,
        public readonly Type $type,
        public readonly RefundLineItemCollection $lineItems = new RefundLineItemCollection(),
        public ?string $externalId = null,
        public readonly bool $allowAmountOnlyFallback = false,
    ) {
    }

    /**
     * Returns a copy of this context with every line item removed.
     *
     * Turns a line-item refund into an amount-only refund: the transaction, amount,
     * merchant reference, type, external ID and fallback option are kept as they are.
     */
    public function withoutLineItems(): self
    {
        return new self(
            transactionId: $this->transactionId,
            amount: $this->amount,
            merchantReference: $this->merchantReference,
            type: $this->type,
            lineItems: new RefundLineItemCollection(),
            externalId: $this->externalId,
            allowAmountOnlyFallback: $this->allowAmountOnlyFallback,
        );
    }
}
