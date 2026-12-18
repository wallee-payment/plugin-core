<?php

declare(strict_types=1);

namespace Wallee\PluginCore\LineItem;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\Exception\LineItemConsistencyException;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Settings\Settings;

#[LogContext(domain: 'transaction', subdomain: 'checkout')]
class LineItemConsistencyService
{
    use DomainLoggerTrait;
    private const ADJUSTMENT_NAME = 'Rounding Adjustment';
    private const ADJUSTMENT_SKU = 'rounding-adjustment';

    public function __construct(
        private readonly Settings $settings,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Ensures consistency between the shop's expected total and the line item sum.
     *
     * Each line item is first rounded to the currency. The customer is charged the
     * sum of those rounded line items, so it must match the order total. If a
     * discrepancy exists (usually due to rounding or tax calculation differences),
     * we add a "Rounding Adjustment" line item.
     *
     * @param LineItem[] $lineItems The original line items from the shop.
     * @param float $expectedTotal The grand total the shop expects the customer to pay.
     * @param CurrencyCode $currencyCode The currency, used to round to the correct number of decimal places.
     * @param int|null $spaceId The unique space identifier for log tracing.
     * @param int|null $transactionId The unique transaction identifier for log tracing.
     * @return LineItemCollection The rounded line items, potentially including an adjustment.
     * @throws LineItemConsistencyException If the discrepancy is too large to safely auto-correct.
     */
    public function ensureConsistency(
        array $lineItems,
        float $expectedTotal,
        CurrencyCode $currencyCode,
        ?int $spaceId = null,
        ?int $transactionId = null,
    ): LineItemCollection {
        $lineItems = $this->roundToCurrency($lineItems, $currencyCode);
        $expectedTotal = $currencyCode->round($expectedTotal);
        $calculatedTotal = $currencyCode->round(
            array_sum(array_map(fn (LineItem $item) => $item->amountIncludingTax, $lineItems)),
        );
        $difference = $expectedTotal - $calculatedTotal;

        // Perfect Match: No action needed.
        if (abs($difference) < 0.000001) {
            return new LineItemCollection(...$lineItems);
        }

        // Feature Disabled: We abort rather than charge the customer a different
        // amount than the order total.
        if (!$this->settings->isLineItemConsistencyEnabled()) {
            $this->logger->warning(
                "Line item discrepancy detected but consistency enforcement is DISABLED. Aborting: the customer would be charged a different amount than the order total.",
                [
                    'expectedAmount' => $expectedTotal,
                    'calculatedAmount' => $calculatedTotal,
                    'difference' => $currencyCode->round($difference),
                    'spaceId' => $spaceId,
                    'transactionId' => $transactionId,
                ],
            );
            throw new LineItemConsistencyException(
                "Mismatch found ($difference) but auto-correction is DISABLED.",
                new LocalizedString('Line item discrepancy detected but auto-correction is disabled.'),
            );
        }

        // Safety Guard: A difference larger than a few minor units (10 by default:
        // 0.10 EUR, 10 JPY, 0.010 BHD) usually indicates a configuration error
        // (e.g., missing tax, wrong currency) rather than a simple rounding error.
        // Auto-correcting large amounts is risky for accounting. Both sides are
        // compared as whole minor units, so a gap exactly at the cap is allowed.
        $decimals = $currencyCode->decimals();
        $maxMinorUnits = $this->settings->getLineItemConsistencyMaxMinorUnits();
        $differenceMinorUnits = (int) round(abs($difference) * (10 ** $decimals));
        if ($differenceMinorUnits > $maxMinorUnits) {
            $threshold = number_format($maxMinorUnits / (10 ** $decimals), $decimals, '.', '');
            $roundedDifference = number_format($currencyCode->round($difference), $decimals, '.', '');
            $msg = "Rounding difference ({$roundedDifference} {$currencyCode}) exceeds safety threshold ({$threshold} {$currencyCode}). Aborting.";
            $this->logger->error("Rounding difference exceeds safety threshold; aborting.", [
                'difference' => $currencyCode->round($difference),
                'threshold' => (float) $threshold,
                'currency' => $currencyCode->value,
                'spaceId' => $spaceId,
                'transactionId' => $transactionId,
            ]);
            throw new LineItemConsistencyException(
                $msg,
                new LocalizedString('Rounding difference exceeds safety threshold.'),
            );
        }

        // Fix it: Append a system-generated line item to balance the total.
        $this->logger->info(
            "Line item discrepancy detected; appending 'Rounding Adjustment' line item so the charged amount matches the order total.",
            [
                'expectedAmount' => $expectedTotal,
                'calculatedAmount' => $calculatedTotal,
                'difference' => $currencyCode->round($difference),
                'spaceId' => $spaceId,
                'transactionId' => $transactionId,
            ],
        );

        // Intentionally no tax on the adjustment item. Tax on a penny-level
        // discrepancy (e.g. $0.01) mathematically rounds to zero anyway, so
        // there is nothing meaningful to charge. What matters is that the
        // line items sum to the order total, so the customer is charged
        // exactly that. Reverse-engineering a tax rate for this adjustment
        // (especially on mixed-tax-rate orders) is fragile; sending it
        // tax-free is the safest, industry-standard approach.
        $adjustmentItem = new LineItem();
        $adjustmentItem->uniqueId = self::ADJUSTMENT_SKU;
        $adjustmentItem->sku = self::ADJUSTMENT_SKU;
        $adjustmentItem->name = self::ADJUSTMENT_NAME;
        $adjustmentItem->quantity = 1;
        $adjustmentItem->amountIncludingTax = $currencyCode->round($difference);
        $adjustmentItem->unitPriceIncludingTax = $currencyCode->round($difference);
        $adjustmentItem->type = $difference < 0 ? LineItem::TYPE_DISCOUNT : LineItem::TYPE_FEE;
        $adjustmentItem->shippingRequired = false;

        $lineItems[] = $adjustmentItem;

        return new LineItemCollection(...$lineItems);
    }

    /**
     * Rounds each line item's amount and discount to the currency's decimal places,
     * since the API rejects an amount with more decimals than the currency has.
     *
     * @param LineItem[] $lineItems
     * @param CurrencyCode $currencyCode The currency the amounts are rounded to.
     * @return LineItem[] Rounded copies, so the shop's own line items stay unchanged.
     */
    private function roundToCurrency(array $lineItems, CurrencyCode $currencyCode): array
    {
        $rounded = [];
        foreach ($lineItems as $item) {
            $copy = clone $item;
            $copy->amountIncludingTax = $currencyCode->round($item->amountIncludingTax);
            if ($item->discountIncludingTax !== null) {
                $copy->discountIncludingTax = $currencyCode->round($item->discountIncludingTax);
            }
            $rounded[] = $copy;
        }

        return $rounded;
    }

    /**
     * Sanitizes negative quantities or discounts to ensure a non-negative total.
     *
     * Most payment gateways do not support transactions with a total amount <= 0.
     * This occurs when discounts exceed the value of the products (e.g. combined gift cards).
     * We cap the discounts proportionally to keep the total at exactly zero, allowing
     * the transaction to be created as "Free" in the Wallee Portal.
     * The capped amounts are rounded to the currency, since the API rejects an amount
     * with more decimals than the currency has.
     *
     * @param LineItem[] $lineItems
     * @param CurrencyCode $currencyCode The currency the capped amounts are rounded to.
     * @return LineItemCollection The sanitized list (cloned to avoid side effects).
     */
    public function sanitizeNegativeLineItems(array $lineItems, CurrencyCode $currencyCode): LineItemCollection
    {
        $totalSum = 0.0;
        $discountSum = 0.0;

        foreach ($lineItems as $item) {
            $totalSum += $item->amountIncludingTax;
            if ($item->type === LineItem::TYPE_DISCOUNT && $item->amountIncludingTax < 0) {
                $discountSum += $item->amountIncludingTax;
            }
        }

        // If total is non-negative (within float epsilon), nothing to do.
        if ($totalSum >= -0.00000001) {
            return new LineItemCollection(...$lineItems);
        }

        // If no discounts found to heal, we cannot fix the negative total here.
        if (abs($discountSum) < 0.00000001) {
            return new LineItemCollection(...$lineItems);
        }

        $this->logger->warning("Transaction total was negative. Auto-capped discounts to equal product value.");

        /**
         * The capping factor calculation:
         * We want NewTotalSum = 0.
         * NewTotalSum = (TotalSum - DiscountSum) + NewDiscountSum.
         * 0 = (TotalSum - DiscountSum) + (DiscountSum * Factor).
         * -(TotalSum - DiscountSum) = DiscountSum * Factor.
         * Factor = (DiscountSum - TotalSum) / DiscountSum.
         */
        $targetDiscount = $currencyCode->round($discountSum - $totalSum);
        $factor = $targetDiscount / $discountSum;

        $sanitizedItems = [];
        $cappedSum = 0.0;
        $largest = null;
        foreach ($lineItems as $item) {
            $cloned = clone $item;
            if ($cloned->type === LineItem::TYPE_DISCOUNT && $cloned->amountIncludingTax < 0) {
                if ($largest === null || $item->amountIncludingTax < $largest['original']) {
                    $largest = ['item' => $cloned, 'original' => $item->amountIncludingTax];
                }
                $cloned->amountIncludingTax = $currencyCode->round($cloned->amountIncludingTax * $factor);
                $cappedSum += $cloned->amountIncludingTax;
            }
            $sanitizedItems[] = $cloned;
        }

        // Rounding each discount can leave the total a minor unit off zero. The
        // largest discount absorbs that difference.
        if ($largest !== null) {
            $largest['item']->amountIncludingTax = $currencyCode->round(
                $largest['item']->amountIncludingTax + $targetDiscount - $cappedSum,
            );
        }

        return new LineItemCollection(...$sanitizedItems);
    }
}
