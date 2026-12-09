<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\GlobalData\Currency\CurrencyRoundingService;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;

/**
 * Calculates the refund amount implied by a line item reduction.
 *
 * Platforms should use {@see calculateReduction()} to compute the amount for
 * each line item reduction *before* submitting a `RefundContext`, so the amount
 * they send as `RefundContext::$amount` (or its sum across several reductions)
 * matches exactly what the API expects for those reductions.
 */
final class RefundCalculator
{
    /**
     * Calculates the total reduction amount for a single line item.
     *
     * A returned unit is worth its share of the line's current total, rounded once
     * to the currency; a unit price reduction is applied to each unit kept:
     *
     *     round(amountIncludingTax × returnedQuantity ÷ quantity)
     *         + round(unitPriceReduction × (quantity − returnedQuantity))
     *
     * Both terms are rounded half up to the currency's decimals. Returning 2 of 3
     * units of a 10.00 line is worth 6.67; returning them one at a time gives 3.33,
     * 3.34 and 3.33, because the line is re-priced after each refund.
     *
     * @param LineItem $item The line as it stands now, as returned by
     *        {@see RefundService::getRefundableLineItems()} — not the original cart line.
     * @param RefundLineItem $reduction The requested reduction for this line item.
     * @param string $currencyCode The ISO 4217 code of the transaction's currency.
     * @return float The total reduction amount for this line item.
     */
    public static function calculateReduction(LineItem $item, RefundLineItem $reduction, string $currencyCode): float
    {
        $returnedShare = $item->quantity != 0.0
            ? CurrencyRoundingService::round(
                round($item->amountIncludingTax * $reduction->returnedQuantity / $item->quantity, 8),
                $currencyCode,
            )
            : 0.0;
        $keptReduction = CurrencyRoundingService::round(
            $reduction->unitPriceReduction * ($item->quantity - $reduction->returnedQuantity),
            $currencyCode,
        );

        return CurrencyRoundingService::round($returnedShare + $keptReduction, $currencyCode);
    }
}
