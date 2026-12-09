<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\GlobalData\Currency\CurrencyRoundingService;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\Exception\RefundException;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionService;

/**
 * Manages the processing and validation of refund requests.
 *
 * This service ensures that refunds follow the API's rules: they must not exceed
 * what is left on the transaction nor leave a negative total behind, and they must
 * be consistent with the line item reductions specified.
 */
#[LogContext(domain: 'refund')]
class RefundService
{
    use DomainLoggerTrait;
    /**
     * @param RefundGatewayInterface $gateway Interface to the persistence or API layer for refunds.
     * @param TransactionService $transactionService Used to fetch the parent transaction for validation.
     * @param InvoiceService $invoiceService Used to find what was captured, when no refund exists yet.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private readonly RefundGatewayInterface $gateway,
        private readonly TransactionService $transactionService,
        private readonly InvoiceService $invoiceService,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Orchestrates the creation of a new refund.
     *
     * The refund is checked against what is left on the transaction: the line items
     * after the latest refund that has not failed (pending ones included), otherwise
     * those of the transaction's invoice, otherwise those of the transaction. It is
     * rejected when:
     * - there are no line items and no amount;
     * - the amount, or the sum of the line item reductions, is not greater than zero;
     * - the amount exceeds the total left, or the refund would leave a negative total
     *   (a product refunded without its discount line);
     * - a line item is not left, its returned quantity is negative or above the
     *   quantity left, or its unit price reduction is larger than the unit price left
     *   or of the opposite sign (on a discount line both are negative).
     *
     * These checks assume the transaction was captured once: with several captures,
     * the API checks the refund against a single capture and may decide otherwise,
     * and its rejection throws a RefundException.
     *
     * Discount lines can be refunded, together with the products: with a product
     * of 100.00 and a discount of -10.00 left, refunding the product alone would
     * leave -10.00 behind, so refund both lines for 90.00.
     *
     * When building the RefundContext for a partial, line-item-level refund,
     * source the line items from {@see getRefundableLineItems()} — not the
     * original Transaction cart — and leave `$context->amount` null: the amount is
     * computed from the line items, and the returned refund reports the amount
     * refunded. The checks above then apply to the sum of the reductions. To show
     * that amount beforehand, use {@see RefundCalculator::calculateReduction()}.
     *
     * An amount-only refund (no line items) needs an amount.
     *
     * When an amount is given with line items, it must match the sum of the
     * reductions at the currency's precision; otherwise the refund is rejected,
     * whatever the size of the gap. With {@see RefundContext::$allowAmountOnlyFallback}
     * on, the amount is refunded without line items instead, and a warning is logged:
     * the API then records only the amount, not which items came back. Every other
     * check above still applies first, so a request that breaks one is rejected and
     * never sent as an amount-only refund.
     *
     * @param int $spaceId The identity space.
     * @param RefundContext $context The refund details (amount, line items, external ref).
     * @return Refund The persisted refund object.
     * @throws InvalidRefundException If business invariants are violated.
     * @throws \Throwable If the transaction, its refunds or its invoice cannot be read.
     */
    public function createRefund(int $spaceId, RefundContext $context): Refund
    {
        $this->logger->debug("Starting refund process.", [
            'transactionId' => $context->transactionId,
            'spaceId' => $spaceId,
        ]);

        // Transaction State Retrieval
        $originalTransaction = $this->transactionService->getTransaction($spaceId, $context->transactionId);

        // Validate the refund context against what is left on the transaction.
        $base = $this->resolveBase($spaceId, $context->transactionId, $originalTransaction);
        if ($this->validateRefund($originalTransaction, $base, $context)) {
            $context = $context->withoutLineItems();
        }

        // Gateway Execution
        return $this->gateway->refund($spaceId, $context);
    }


    /**
     * Returns the line items that are still refundable for a transaction.
     *
     * These are the line items left after the latest refund that has not failed
     * (pending ones included); when there is no such refund, those of the
     * transaction's invoice, which after a partial capture holds only what was
     * captured; when there is no invoice either, those of the transaction.
     * Refunds are checked against the same line items.
     *
     * Discount lines and lines with a zero amount are included: refund a discount
     * line together with the products it applies to, or the refund leaves a
     * negative total behind and is rejected.
     *
     * When constructing a RefundContext for a partial line-item reduction
     * from the items returned here, compute each reduction's amount with
     * {@see RefundCalculator::calculateReduction()}.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The parent transaction ID.
     * @return LineItemCollection The line items still available for refunding.
     * @throws RefundException If the latest refund that has not failed does not report its reduced line items.
     * @throws \Throwable If the transaction, its refunds or its invoice cannot be read.
     */
    public function getRefundableLineItems(int $spaceId, int $transactionId): LineItemCollection
    {
        return $this->resolveBase($spaceId, $transactionId);
    }

    /**
     * Resolves what is left on a transaction to refund: the base every refund is checked against.
     *
     * The base is the first of these that exists:
     * 1. the reduced line items of the latest refund that has not failed (pending,
     *    scheduled, manual-check and newly created refunds count);
     * 2. the line items of the newest invoice of the transaction that is not canceled;
     * 3. the line items of the transaction.
     *
     * A read failure is passed on: falling back to a less accurate base could
     * overstate what is left.
     *
     * @param Transaction|null $transaction The transaction, when already loaded; read only if needed.
     * @throws RefundException If the latest refund that has not failed does not report its reduced line items.
     */
    private function resolveBase(int $spaceId, int $transactionId, ?Transaction $transaction = null): LineItemCollection
    {
        $latestRefund = null;
        foreach ($this->gateway->findByTransaction($spaceId, $transactionId) as $refund) {
            if ($refund->state === State::FAILED) {
                continue;
            }
            if ($latestRefund === null || $this->isMoreRecent($refund, $latestRefund)) {
                $latestRefund = $refund;
            }
        }

        if ($latestRefund !== null) {
            // Without the reduced state, the remaining items are unknown; reporting an empty
            // list would present that as "nothing left to refund".
            if ($latestRefund->reducedLineItems === null) {
                throw new RefundException(
                    "Refund {$latestRefund->id} of transaction {$transactionId} in space {$spaceId} reports no reduced line items.",
                    new LocalizedString("Unable to determine the remaining refundable items."),
                );
            }

            return $latestRefund->reducedLineItems;
        }

        $invoice = $this->invoiceService->search($spaceId, new InvoiceSearchCriteria(
            limit: 1,
            sortField: 'id',
            sortOrder: 'DESC',
            filters: [
                'completion.lineItemVersion.transaction.id' => $transactionId,
                new SearchFilter('state', SearchOperator::NOT_EQUALS, 'CANCELED'),
            ],
        ))->first();

        if ($invoice !== null) {
            return $invoice->lineItems;
        }

        $transaction ??= $this->transactionService->getTransaction($spaceId, $transactionId);

        return new LineItemCollection(...$transaction->lineItems);
    }

    /**
     * Whether $candidate is a more recent refund than $current, preferring
     * the creation timestamp and falling back to the sequential ID.
     */
    private function isMoreRecent(Refund $candidate, Refund $current): bool
    {
        $candidateTime = $candidate->createdOn?->getTimestamp();
        $currentTime = $current->createdOn?->getTimestamp();
        if ($candidateTime !== null && $currentTime !== null && $candidateTime !== $currentTime) {
            return $candidateTime > $currentTime;
        }

        return $candidate->id > $current->id;
    }

    /**
     * Fetches all refunds associated with a specific transaction.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The parent transaction ID.
     * @return RefundCollection List of existing refunds.
     */
    /**
     * Finds a single refund by its own ID.
     *
     * Chiefly used from a webhook handler: a refund notification carries a refund
     * ID but no transaction ID, so this is what resolves the rest of the record.
     *
     * @param int $spaceId The space ID.
     * @param int $refundId The refund ID.
     * @return Refund The refund.
     * @throws RefundException If the refund cannot be read.
     */
    public function findById(int $spaceId, int $refundId): Refund
    {
        return $this->gateway->findById($spaceId, $refundId);
    }

    public function getRefunds(int $spaceId, int $transactionId): RefundCollection
    {
        return $this->gateway->findByTransaction($spaceId, $transactionId);
    }

    /**
     * Helper to find a specific line item by its identifier.
     *
     * @param LineItem[] $lineItems Search space.
     * @param string $uniqueId Target ID.
     * @return LineItem|null The found item or null.
     */
    private function findLineItem(array $lineItems, string $uniqueId): ?LineItem
    {
        foreach ($lineItems as $item) {
            if ($item->uniqueId === $uniqueId) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Validates the refund request against what is left on the transaction.
     *
     * @param Transaction $originalTransaction
     * @param LineItemCollection $base What is left to refund, see {@see resolveBase()}.
     * @param RefundContext $context
     * @throws InvalidRefundException
     * @return bool Whether to send the refund without its line items: the amount does not
     *              match them and the caller allowed the amount-only fallback.
     */
    private function validateRefund(Transaction $originalTransaction, LineItemCollection $base, RefundContext $context): bool
    {
        // Every amount is compared at the currency's precision, so float noise never matters.
        $currencyCode = $originalTransaction->currency ?? '';
        $transactionId = $originalTransaction->id;

        if ($context->amount === null && $context->lineItems->isEmpty()) {
            throw new InvalidRefundException(
                "Refund for transaction {$transactionId} has neither line items nor an amount: an amount-only refund needs an amount.",
                new LocalizedString("An amount-only refund needs an amount."),
            );
        }

        // Without an amount, the line item reductions decide it: the checks below
        // apply to their sum instead.
        if ($context->amount !== null
            && CurrencyRoundingService::round($context->amount, $currencyCode) <= 0.0
        ) {
            throw new InvalidRefundException(
                sprintf(
                    "Refund amount %s for transaction %d must be greater than zero.",
                    CurrencyRoundingService::format($context->amount, $currencyCode),
                    $transactionId,
                ),
                new LocalizedString("Refund amount must be greater than zero."),
            );
        }

        // What is left is the total of the base, discounts included.
        $remainingAmount = 0.0;
        foreach ($base as $line) {
            $remainingAmount += $line->amountIncludingTax;
        }
        $remainingAmount = CurrencyRoundingService::round($remainingAmount, $currencyCode);

        $calculatedTotalReduction = 0.0;

        // Every rule runs before the consistency check, so a broken request is rejected
        // rather than turned into an amount-only refund.
        if (!$context->lineItems->isEmpty()) {
            foreach ($context->lineItems as $refundItem) {
                $uId = $refundItem->uniqueId;
                $quantity = $refundItem->returnedQuantity;

                $baseItem = $this->findLineItem($base->all(), $uId);

                if (!$baseItem) {
                    throw new InvalidRefundException(
                        "Line item with Unique ID '$uId' not found in the remaining line items of transaction {$transactionId}.",
                        new LocalizedString("Line item with Unique ID '$uId' not found in the remaining line items."),
                    );
                }

                if ($quantity < 0.0) {
                    throw new InvalidRefundException(
                        "Refund quantity $quantity for item '$uId' in transaction {$transactionId} cannot be negative.",
                        new LocalizedString("Refund quantity cannot be negative."),
                    );
                }

                // A refund quantity above the remaining quantity is an error.
                if ($quantity > $baseItem->quantity) {
                    throw new InvalidRefundException(
                        "Refund quantity $quantity for item '$uId' exceeds remaining quantity {$baseItem->quantity} in transaction {$transactionId}.",
                        new LocalizedString("Refund quantity exceeds remaining quantity."),
                    );
                }

                $this->assertUnitPriceReductionFits($baseItem, $refundItem, $currencyCode, $transactionId);

                // Calculate the reduction this item implies, valued the way the API values it.
                $itemTotalReduction = RefundCalculator::calculateReduction($baseItem, $refundItem, $currencyCode);

                // On a discount line both are negative, so compare their sizes.
                if (abs(CurrencyRoundingService::round($itemTotalReduction, $currencyCode))
                    > abs(CurrencyRoundingService::round($baseItem->amountIncludingTax, $currencyCode))
                ) {
                    throw new InvalidRefundException(
                        sprintf(
                            "Refund amount %s for item '%s' exceeds remaining item amount %s in transaction %d.",
                            CurrencyRoundingService::format($itemTotalReduction, $currencyCode),
                            $uId,
                            CurrencyRoundingService::format($baseItem->amountIncludingTax, $currencyCode),
                            $transactionId,
                        ),
                        new LocalizedString("Refund amount exceeds remaining item amount."),
                    );
                }

                $calculatedTotalReduction += $itemTotalReduction;
            }

            $calculatedTotalReduction = CurrencyRoundingService::round($calculatedTotalReduction, $currencyCode);

            // A discount reduced on its own makes the refund negative.
            if ($calculatedTotalReduction <= 0.0) {
                throw new InvalidRefundException(
                    sprintf(
                        "The line item reductions add up to %s for transaction %d; a refund must be greater than zero.",
                        CurrencyRoundingService::format($calculatedTotalReduction, $currencyCode),
                        $transactionId,
                    ),
                    new LocalizedString("The line item reductions must add up to more than zero."),
                );
            }

            // A product refunded without its discount leaves a negative total behind.
            $totalLeft = CurrencyRoundingService::round($remainingAmount - $calculatedTotalReduction, $currencyCode);
            if ($totalLeft < 0.0) {
                throw new InvalidRefundException(
                    sprintf(
                        "The refund would leave a negative total of %s on transaction %d. Refund the discount lines together with the products.",
                        CurrencyRoundingService::format($totalLeft, $currencyCode),
                        $transactionId,
                    ),
                    new LocalizedString("The refund would leave a negative total. Refund the discounts together with the products."),
                );
            }
        }

        // The amount may not exceed what is left, which also keeps an amount-only refund
        // from leaving a negative total behind.
        $refundAmount = $context->amount ?? $calculatedTotalReduction;
        if (CurrencyRoundingService::round($refundAmount, $currencyCode) > $remainingAmount) {
            $this->logger->error("Validation failed: refund amount exceeds the remaining amount.", [
                'transactionId' => $context->transactionId,
                'requestedAmount' => $refundAmount,
                'remainingAmount' => $remainingAmount,
            ]);
            throw new InvalidRefundException(
                "Refund amount {$refundAmount} exceeds the remaining amount {$remainingAmount} for transaction {$context->transactionId}.",
                new LocalizedString("Refund amount exceeds the remaining amount."),
            );
        }

        // Consistency Check: a given amount must match the sum of the line item reductions.
        // Without an amount there is nothing to compare: the API computes it.
        if ($context->amount === null
            || $context->lineItems->isEmpty()
            || CurrencyRoundingService::areAmountsEqual($calculatedTotalReduction, $context->amount, $currencyCode)
        ) {
            return false;
        }

        // A gap of any size means the amount and the line items disagree. Only the caller
        // can say which one is right.
        if (!$context->allowAmountOnlyFallback) {
            throw new InvalidRefundException(
                sprintf(
                    "Consistency Error: Total provided refund amount (%s) does not match the sum of line item reductions (%s) for transaction %d. "
                    . "Leave the amount out to refund the line items, or allow the amount-only fallback to refund the amount without line items.",
                    CurrencyRoundingService::format($context->amount, $currencyCode),
                    CurrencyRoundingService::format($calculatedTotalReduction, $currencyCode),
                    $transactionId,
                ),
                new LocalizedString("Total refund amount does not match the sum of line item reductions."),
            );
        }

        $this->logger->warning("Refund amount does not match the line items: refunding the amount without line items, as allowed.", [
            'transactionId' => $transactionId,
            'amount' => $context->amount,
            'lineItemTotal' => $calculatedTotalReduction,
            'gap' => CurrencyRoundingService::round($context->amount - $calculatedTotalReduction, $currencyCode),
        ]);

        return true;
    }

    /**
     * Checks a unit price reduction against the unit price left on its line.
     *
     * The unit price left is the line's amount divided by its quantity, at 8 decimals
     * and not rounded to the currency, as the API computes it; the reduction is taken
     * as given, at 8 decimals, since it is sent unrounded. The reduction may not be
     * larger than that unit price, and must have the same sign: on a discount line
     * both are negative. A zero reduction always fits; a line with no quantity left
     * accepts nothing else.
     *
     * @throws InvalidRefundException
     */
    private function assertUnitPriceReductionFits(
        LineItem $baseItem,
        RefundLineItem $refundItem,
        string $currencyCode,
        int $transactionId,
    ): void {
        $reduction = round($refundItem->unitPriceReduction, 8);
        if ($reduction == 0.0) {
            return;
        }

        $uId = $refundItem->uniqueId;
        $formattedReduction = CurrencyRoundingService::formatPrecise($reduction, $currencyCode);

        if ($baseItem->quantity == 0.0) {
            throw new InvalidRefundException(
                "Unit price reduction $formattedReduction for item '$uId' in transaction $transactionId is not allowed: no quantity is left on the line.",
                new LocalizedString("A line with no quantity left accepts no unit price reduction."),
            );
        }

        $unitPriceLeft = round($baseItem->amountIncludingTax / $baseItem->quantity, 8);
        // For display only: the checks below use the 8-decimal values.
        $formattedUnitPrice = CurrencyRoundingService::formatPrecise($unitPriceLeft, $currencyCode);

        if ($unitPriceLeft == 0.0 || ($reduction > 0.0) !== ($unitPriceLeft > 0.0)) {
            throw new InvalidRefundException(
                "Unit price reduction $formattedReduction for item '$uId' in transaction $transactionId must have the same sign as the unit price left, $formattedUnitPrice.",
                new LocalizedString("The unit price reduction must have the same sign as the unit price."),
            );
        }

        if (abs($reduction) > abs($unitPriceLeft)) {
            throw new InvalidRefundException(
                "Unit price reduction $formattedReduction for item '$uId' exceeds the unit price left, $formattedUnitPrice, in transaction $transactionId.",
                new LocalizedString("The unit price reduction exceeds the unit price."),
            );
        }
    }
}
