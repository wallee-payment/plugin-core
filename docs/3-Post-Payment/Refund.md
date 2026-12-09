# Refund

A **refund** returns money to the customer against a transaction that has already been captured. Three shapes are supported:

- **Full refund** — the entire remaining balance.
- **Partial, flat-amount refund** — a fixed sum off the transaction, with no particular item attached.
- **Line-item refund** — specific items, either *returning stock* (the customer sends goods back) or as a *price reduction* (they keep the goods, you refund some money).

## Key Components

- **RefundService**: The entry point — validates and executes refunds, computes what remains refundable, and reads refunds back. It is built with an `InvoiceService`, which tells it what was captured.
- **RefundContext**: A DTO describing the refund to create (amount, line items, type).
- **Refund**: The result — `id`, `transactionId`, `amount` and its `currency`, `state`, and on failure a localized `failureReason` plus `createdOn` / `failedOn` timestamps.

## Step 1: Determining What Is Refundable

Before refunding anything, ask what is still refundable. Don't compute this yourself, and don't read the line items off the original `Transaction` — a transaction can be partially captured, so the original cart doesn't reflect what was actually charged.

`getRefundableLineItems()` gives you what is left on the transaction in one call, resolved from any refunds already issued and the [Transaction Invoice](Invoice.md):

```php
$refundable = $refundService->getRefundableLineItems($spaceId, $transactionId);

foreach ($refundable as $item) {
    echo $item->name . ": " . $item->amountIncludingTax . " (qty " . $item->quantity . ")";
}
```

Every line left is returned, discount lines and zero-amount lines included: to refund a whole order, refund its discount lines together with its products (see [Discounts](#discounts)). If the refunds or the invoice cannot be read, or the latest refund does not report what it left, the call throws a `RefundException` rather than guess what is left.

### What a Refund Is Checked Against

What is left: after the latest refund that has not failed (pending ones included), otherwise the invoice, otherwise the order. After a partial capture, that is only what was captured.

`getRefundableLineItems()` returns these line items, and `createRefund()` checks every refund against the same ones.

👉 **See this in action:** [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php)

## Step 2: Creating the Refund

Build a `RefundContext` and hand it to the service. Omit `lineItems` for a flat-amount refund, which needs an `amount`. To refund specific items, pass a `RefundLineItemCollection` and leave `amount` out (see [Advanced](#advanced-partial-refunds--price-reductions) below):

```php
// lineItems defaults to an empty collection: a flat-amount refund.
$context = new RefundContext(
    transactionId: 123,
    amount: 50.00,
    merchantReference: 'order-1001-refund-1',
    type: Type::MERCHANT_INITIATED_ONLINE,
);

$refund = $refundService->createRefund($spaceId, $context);
```

The service validates the request before calling the API, with the same rules the API applies (see [Amounts Are Checked at the Currency's Precision](#amounts-are-checked-at-the-currencys-precision)): a request that breaks one throws `InvalidRefundException` without a network round trip. A rejection from the API throws `RefundException`, carrying a localized reason.

👉 **See this in action:** [refund_lifecycle_and_amount.php](../examples/3-Post-Payment/refund_lifecycle_and_amount.php)

## Step 3: Handling & Tracking Refunds

Refunds resolve asynchronously, so a refund you just created may still be pending. List every refund on a transaction with `getRefunds()`:

```php
foreach ($refundService->getRefunds($spaceId, $transactionId) as $refund) {
    echo $refund->amount . ' ' . $refund->currency; // e.g. "10.5 EUR"
    echo $refund->state->value;
    echo $refund->failureReason?->localize('en-US'); // set on a FAILED refund
    echo $refund->failedOn?->format(\DATE_ATOM);
}
```

`currency` is the ISO 4217 code of the transaction the refund belongs to, so it is the currency the customer was charged in, not necessarily the one your order was placed in. Use it when you record the refund in your own system. It is `null` only if the API does not report the transaction's currency; in that case read it from the transaction (`TransactionService::getTransaction()`).

A refund webhook, however, carries a **refund ID and no transaction ID** — so `getRefunds()` is no help there. `findById()` is what resolves the rest of the record, including the transaction it belongs to:

```php
$refund = $refundService->findById($spaceId, $refundId);

echo $refund->transactionId; // resolved from the API payload
echo $refund->state->value;
```

See [Webhook Processor](../4-Background-Tasks/Webhook-Processor.md) for handling the incoming notification itself.

👉 **See this in action:** [refund_lifecycle_and_amount.php](../examples/3-Post-Payment/refund_lifecycle_and_amount.php)

## Advanced: Partial Refunds & Price Reductions

`RefundContext::$lineItems` holds `RefundLineItem` objects, each carrying a `returnedQuantity` and a `unitPriceReduction`. The crucial detail: `unitPriceReduction` is the reduction **per unit**, not the total for that line.

A line item reduction is worth:

- **For each returned unit, its share of the line's current total**, rounded to the currency. Returning 2 of 3 units of a line that costs 10.00 in total is worth **6.67**: two thirds of 10.00, rounded once.
- **The unit price reduction for each unit kept.** Reducing the price of 2 kept units by 10.00 each is worth 20.00.

"Current" matters: after each refund the remaining line is re-priced, and the next refund is valued against what is left. Returning the same 3 × 10.00 line one unit at a time gives **3.33**, then **3.34** (half of the remaining 6.67), then **3.33** (the last unit, worth the remaining 3.33). The refunds always add up to the line total, 10.00.

For a line-item refund, leave `amount` out: the amount is computed from the line items, and the refund reports the amount refunded in `$refund->amount`. You can't get the cents wrong that way: 2 × 3.33 would be 6.66, while 2 of 3 units of a 10.00 line are worth 6.67.

So to refund 20.00 across 2 units of a 150.00 item *without* taking stock back, set `returnedQuantity: 0` and `unitPriceReduction: 10.00`:

```php
$refundLineItem = new RefundLineItem(uniqueId: 'product-1', returnedQuantity: 0, unitPriceReduction: 10.00);

$context = new RefundContext(
    transactionId: 123,
    amount: null, // computed from the line items
    merchantReference: 'order-1001-refund-2',
    type: Type::MERCHANT_INITIATED_ONLINE,
    lineItems: new RefundLineItemCollection($refundLineItem), // returnedQuantity 0 = price reduction
);

$refund = $refundService->createRefund($spaceId, $context);
echo $refund->amount; // 20.00
```

To show the amount before refunding, for example on a confirmation screen, use `RefundCalculator::calculateReduction()` instead of doing the math yourself. Pass it the line as returned by `getRefundableLineItems()`, the reduction and the transaction's currency:

```php
$amount = RefundCalculator::calculateReduction($lineItem, $refundLineItem, $transaction->currency);
```

👉 **See this in action:** [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php)

### Amounts Are Checked at the Currency's Precision

PluginCore checks a refund against what is left on the transaction as a whole, which fits a transaction captured once. The API checks a refund against a single capture. When a transaction was captured several times, PluginCore's checks can let through a refund the API rejects, or reject one it would accept. The API's answer is final: a rejection there throws a `RefundException`.

Before calling the API, PluginCore validates the request locally. The amount rules apply to `RefundContext::$amount` when given, or to the sum of the line item reductions when it is left out. Amounts are compared after rounding to the number of decimals the transaction's currency uses (2 for EUR, 0 for JPY, 3 for KWD), so floating-point noise never matters, but a real difference of one smallest unit does:

- A refund without line items needs an `amount`.
- The amount must be greater than zero, and may be at most the remaining total: the sum of the line items left on the transaction, discounts included (see [What a Refund Is Checked Against](#what-a-refund-is-checked-against)).
- Each line item must be one of the lines left.
- Its `returnedQuantity` may not be negative, nor exceed the quantity left on the line.
- Its `unitPriceReduction` may not be larger than the unit price left on the line: the line's amount divided by its quantity, not rounded to the currency (2 units for 6.67 leave a unit price of 3.335, so 3.34 is rejected). It must have the same sign: on a discount line, both are negative. A reduction of zero is always allowed; a line with no quantity left allows nothing else.
- A line's reduction may not exceed the amount left on that line.
- The line item reductions must add up to more than zero, and must not leave a negative total behind (see [Discounts](#discounts)).
- When given with line items, `RefundContext::$amount` must match the sum of the line item reductions exactly, unless you allow the amount-only fallback (see [When Line Items Don't Add Up to the Amount](#when-line-items-dont-add-up-to-the-amount)). Leave it out and there is nothing to match.

Each violation throws an `InvalidRefundException`. If the transaction reports no currency, 2 decimals are assumed.

### Discounts

Discount lines can be refunded, together with the products. Take an order with a product of 100.00 and a discount line of -10.00:

- Refunding the product alone would leave -10.00 behind: rejected.
- Refunding the discount alone is not a positive refund: rejected.
- Refunding both lines is accepted, for 90.00.

```php
$context = new RefundContext(
    transactionId: 123,
    amount: null, // 90.00, computed from the line items
    merchantReference: 'order-1001-refund-3',
    type: Type::MERCHANT_INITIATED_ONLINE,
    lineItems: new RefundLineItemCollection(
        new RefundLineItem(uniqueId: 'product-1', returnedQuantity: 1, unitPriceReduction: 0.0),
        new RefundLineItem(uniqueId: 'discount-1', returnedQuantity: 1, unitPriceReduction: 0.0),
    ),
);
```

### When Line Items Don't Add Up to the Amount

This only concerns a refund that passes an `amount` together with line items. Leave the amount out and the question never comes up.

When the amount matches the sum of the line item reductions, the refund is sent with its line items. When it doesn't, by any amount, even a single cent, the amount and the line items disagree, and only you know which one is right:

- **By default, the refund is rejected** with an `InvalidRefundException` that gives both values.
- **With `allowAmountOnlyFallback: true`**, the amount wins: the refund is sent without line items, for exactly the amount you gave, and a warning is logged with both values and the gap.

Every other rule above applies first, in both cases. A request with an unknown line, a negative or too large quantity, a unit price reduction above the unit price, an amount above what is left or a negative total left behind is rejected, and never sent as an amount-only refund.

**Allow the fallback when the amount to refund comes from your shop's own document**, such as a credit note that also refunds shipping or fees that are not line items. A credit note returns 2 of 3 mugs (a line of 3 for 10.00, so the mugs are worth 6.67) and also gives back 2.00 of shipping: the customer must get exactly 8.67.

```php
$context = new RefundContext(
    transactionId: 123,
    amount: 8.67, // the credit note's total: 6.67 for the mugs + 2.00 shipping
    merchantReference: 'credit-note-2001',
    type: Type::MERCHANT_INITIATED_ONLINE,
    lineItems: new RefundLineItemCollection(
        new RefundLineItem(uniqueId: 'mug', returnedQuantity: 2, unitPriceReduction: 0.0),
    ),
    allowAmountOnlyFallback: true, // 8.67 is the truth: refund it without line items
);
```

Without the option, this refund is rejected, because the line items add up to 6.67.

**Don't allow it when the line items are the truth.** Leave the amount out instead: it is then computed from the line items, so it always matches.

Know what an amount-only refund means. The API records only the amount, not which items came back, and what is left on the order is reduced proportionally across its lines. Later refundable quantities can therefore be fractional (for example `2.5` units), and the returned quantities you passed are not reported. Track stock changes on your side regardless of how the refund was sent.

👉 **See this in action:** [refund_amount_only_fallback.php](../examples/3-Post-Payment/refund_amount_only_fallback.php)

## Errors

- **`InvalidRefundException`**: The request violated a business rule and was rejected locally, before any API call.
- **`RefundException`**: The API or transport rejected the refund.

Like every other PluginCore exception, both expose `isRetryable()` — see [Error Handling](../1-Getting-Started/ErrorHandling.md).

## Examples

- [refund_lifecycle_and_amount.php](../examples/3-Post-Payment/refund_lifecycle_and_amount.php): Rejects an amount above what is left, makes a price-reduction refund and a refund of the remaining balance, then lists the refunds, reads one back by its ID and shows what is still refundable (see [Step 2](#step-2-creating-the-refund) and [Step 3](#step-3-handling--tracking-refunds)).
- [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php): Lists what is refundable, discount lines included, then returns one unit without an amount and another with the amount given (see [Advanced](#advanced-partial-refunds--price-reductions)).
- [refund_amount_only_fallback.php](../examples/3-Post-Payment/refund_amount_only_fallback.php): Walks through credit notes on one transaction that also refund shipping: rejected by default, a unit refunded without an amount (with its line item), and the other unit plus shipping refunded as amount-only with the fallback allowed (see [When Line Items Don't Add Up to the Amount](#when-line-items-dont-add-up-to-the-amount)).
- [download_documents.php](../examples/3-Post-Payment/download_documents.php): Downloads the credit note of a refund, along with the transaction's invoice and packing slip.
