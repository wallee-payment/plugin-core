# Refund

A **refund** returns money to the customer against a transaction that has already been captured. Three shapes are supported:

- **Full refund** — the entire remaining balance.
- **Partial, flat-amount refund** — a fixed sum off the transaction, with no particular item attached.
- **Line-item refund** — specific items: units the customer sends back, money for items they keep, or both.

## Key Components

- **RefundService**: The entry point — validates and executes refunds, computes what remains refundable, and reads refunds back. It is built with an `InvoiceService`, which tells it what was captured.
- **RefundContext**: A DTO describing the refund to create (amount, line items, type and your ID for it).
- **Refund**: The result — `id`, `transactionId`, `amount` and its `currency`, `state`, and on failure a localized `failureReason` plus `createdOn` / `failedOn` timestamps.

## Step 1: Determining What Is Refundable

Before refunding anything, ask what is still refundable. Don't compute this yourself, and don't read the line items off the original `Transaction` — a transaction can be partially captured, so the original cart doesn't reflect what was actually charged.

`getRefundableAmount()` returns the amount left to refund, in the transaction's currency: what was captured, less the refunds already made. Show it to the merchant, or use it as the highest amount they can enter:

```php
$amount = $refundService->getRefundableAmount($spaceId, $transactionId); // e.g. 50.00
```

`getRefundableLineItems()` returns the same, line by line:

```php
foreach ($refundService->getRefundableLineItems($spaceId, $transactionId) as $item) {
    echo $item->name . ": " . $item->amountIncludingTax . " (qty " . $item->quantity . ")";
}
```

Every line left is returned, discount lines and zero-amount lines included. You don't have to refund the discount lines yourself (see [Discounts](#discounts)).

Before the transaction is captured, nothing is refundable: the amount is 0 and there are no line items. If the refunds or the invoice cannot be read, or the latest refund does not report what it left, both methods throw rather than guess what is left.

Each line carries the `uniqueId` the transaction was created with, which may differ from the ID your shop set when two lines shared one (see [Unique IDs](../2-Checkout-Flows/StandardCheckout/Checkout.md#unique-ids)). Use that ID in each `RefundLineItem`.

### What a Refund Is Checked Against

What is left: after the latest refund that has not failed (pending ones included), otherwise the [Transaction Invoice](Invoice.md), otherwise the order. After a partial capture, that is only what was captured.

Both methods return it, and `createRefund()` checks every refund against it.

👉 **See this in action:** [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php)

## Step 2: Creating the Refund

Build a `RefundContext` and hand it to the service. Omit `lineItems` for a flat-amount refund, which needs an `amount`. To refund specific items, pass a `RefundLineItemCollection` and leave `amount` out (see [Refunding Line Items](#refunding-line-items) below):

```php
// lineItems defaults to an empty collection: a flat-amount refund.
$context = new RefundContext(
    transactionId: 123,
    amount: 50.00,
    merchantReference: 'order-1001-refund-1',
    type: Type::MERCHANT_INITIATED_ONLINE,
    externalId: 'order-1001-refund-1', // the same when you retry, see below
);

$refund = $refundService->createRefund($spaceId, $context);
```

The service validates the request before calling the API, with the same rules the API applies (see [Amounts Are Checked at the Currency's Precision](#amounts-are-checked-at-the-currencys-precision)): a request that breaks one throws `InvalidRefundException` without a network round trip. A rejection from the API throws `RefundException`, carrying a localized reason.

### Retrying a Refund

When the connection breaks, you can't know whether the refund went through. Send it again with the **same `externalId`**: if the transaction already has a refund with that ID, `createRefund()` returns that refund and the customer is not refunded twice.

* **Create the ID once and save it** before the first attempt, with the refund in your shop. Never generate a new one for a retry.
* **Use a different ID for every other refund** of the transaction. With an ID that was used before, you get the earlier refund back and nothing is refunded, even if the amount is different.
* **Use something stable in your shop**, such as the credit note's ID. It takes 1 to 100 characters and only has to be unique within the transaction.
* **A failed refund keeps its ID.** The retry returns it as `FAILED`, so check the `state`. To try again, use a new ID.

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

`currency` is the [`CurrencyCode`](../1-Getting-Started/GlobalData.md#currency-codes-and-rounding) of the transaction the refund belongs to, so it is the currency the customer was charged in, not necessarily the one your order was placed in. Use its `value` (such as `'CHF'`) when you record the refund in your own system. It is `null` only if the API does not report the transaction's currency; in that case read it from the transaction (`TransactionService::getTransaction()`).

A refund webhook, however, carries a **refund ID and no transaction ID** — so `getRefunds()` is no help there. `findById()` is what resolves the rest of the record, including the transaction it belongs to:

```php
$refund = $refundService->findById($spaceId, $refundId);

echo $refund->transactionId; // resolved from the API payload
echo $refund->state->value;
```

To choose the order's new status, ask the refund whether it left anything to refund:

```php
$status = $refund->isFullyRefunded() ? 'refunded' : 'partially_refunded';
```

`isFullyRefunded()` is true for a `SUCCESSFUL` refund after which nothing is left, earlier refunds included. It looks at what was captured, so don't compare your order total with the refunded amounts instead: after a partial capture, they never match. Refund webhooks can arrive in a different order than the refunds were made, so don't set an order back from "refunded" to "partially refunded".

See [Webhook Processor](../4-Background-Tasks/Webhook-Processor.md) for handling the incoming notification itself.

👉 **See this in action:** [refund_lifecycle_and_amount.php](../examples/3-Post-Payment/refund_lifecycle_and_amount.php)

## Refunding Line Items

Describe the refund as your shop's credit note does: for each line, how many units come back and what the customer gets. Each `RefundLineItem` takes the line's `uniqueId`, a `returnedQuantity`, an `amount`, or both:

```php
$lineItems = new RefundLineItemCollection(
    new RefundLineItem('mug', returnedQuantity: 1),                  // 1 unit, at the price paid
    new RefundLineItem('shirt', returnedQuantity: 1, amount: 36.00), // 1 unit, and 36.00 back
    new RefundLineItem('shipping', amount: 5.00),                    // only money back
);

$context = new RefundContext(
    transactionId: 123,
    amount: null, // computed from the line items
    merchantReference: 'credit-note-2001',
    type: Type::MERCHANT_INITIATED_ONLINE,
    externalId: 'credit-note-2001',
    lineItems: $lineItems,
);

$refund = $refundService->createRefund($spaceId, $context);
echo $refund->amount; // what the customer got back
```

- **Without an `amount`**, the returned units are refunded at the price paid: their share of the line's current total, less their share of the discounts (see [Discounts](#discounts)). Returning 2 of 3 units of a line that costs 10.00 in total gives back **6.67**.
- **With an `amount`**, the customer gets exactly that amount for the line, including tax. Use it when your shop decides the amount, for example after a restocking fee. Send the line's total after discounts, not the price of one unit.

Leave the refund's own `amount` out: it is computed from the line items. To show it before refunding, for example on a confirmation screen, use `calculateRefundAmount()`. It calculates the refund without making it, and throws an `InvalidRefundException` when the line items can't be refunded:

```php
$amount = $refundService->calculateRefundAmount($spaceId, $transactionId, $lineItems);
```

Returning a line one unit at a time always adds up to what was paid for the line: 3 units for 10.00 give **3.33**, then **3.34**, then **3.33**.

**Returned units in the Wallee Portal.** When a line's `amount` is lower than the price paid for the returned units, the customer gets the right amount, but the Portal shows it as a price reduction, without the returned units. Keep track of returned stock in your shop.

👉 **See this in action:** [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php)

### Discounts

When an order has discount lines, a returned product takes its share of them with it. Take an order with a shirt for 40.00, a book for 60.00 and a coupon line of -10.00:

| Refund | The customer gets back | Left on the order |
| --- | --- | --- |
| The shirt | 36.00 (40.00 less 4.00 of the coupon) | The book, and -6.00 of the coupon |
| Then the book | 54.00 (60.00 less the 6.00 left) | Nothing |

Name only the product, and the share is added for you:

```php
new RefundLineItem('shirt', returnedQuantity: 1) // 36.00
```

- **The share follows the amounts.** It is the product's part of the discounted products still on the order, so the shares always add up to the discount.
- **A discount line belongs to the products with the same tax rates**, or to all products when none has them.
- **Shipping and fees take no share.**
- **With an `amount`, the customer gets that amount**, whatever the discount. When it is the price less the share (36.00 here), the refund is recorded as without an amount, with the returned unit. Your shop may round the discount differently: the discount line absorbs a difference of one cent (one smallest unit of the currency).
- **After a refund for less than the price paid, later shares change.** What was kept back stays on the order and still counts. If the shirt is refunded for 30.00 after a fee, the book then gives back 51.43 instead of 54.00. Send the `amount` (54.00) when your shop's credit note states one.
- **To decide the share yourself, name the discount line too**, with a negative amount: `new RefundLineItem('coupon', amount: -5.00)`. Without a quantity or an amount, the discount line is left as it is.

👉 **See this in action:** [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php)

### Amounts Are Checked at the Currency's Precision

PluginCore checks a refund against what is left on the transaction as a whole, which fits a transaction captured once. The API checks a refund against a single capture. When a transaction was captured several times, PluginCore's checks can let through a refund the API rejects, or reject one it would accept. The API's answer is final: a rejection there throws a `RefundException`.

Before calling the API, PluginCore validates the request locally. The amount rules apply to `RefundContext::$amount` when given, or to the sum of the line items when it is left out. Amounts are compared after rounding to the number of decimals the transaction's currency uses (2 for EUR, 0 for JPY, 3 for KWD), so floating-point noise never matters, but a real difference of one smallest unit does:

- The transaction must be captured.
- A refund without line items needs an `amount`.
- The amount must be greater than zero, and may be at most the remaining total: the sum of the line items left on the transaction, discounts included (see [What a Refund Is Checked Against](#what-a-refund-is-checked-against)).
- Each line item must be one of the lines left, and can be named only once.
- Its `returnedQuantity` may not be negative, nor exceed the quantity left on the line.
- Its `amount` may not exceed the amount left on the line, and must have the same sign: on a discount line, both are negative.
- The line items must add up to more than zero, and must not leave a negative total behind: a product's `amount` can't give back more than was paid for the order after discounts.
- When given with line items, `RefundContext::$amount` must match their sum exactly, unless you allow the amount-only fallback (see [When Line Items Don't Add Up to the Amount](#when-line-items-dont-add-up-to-the-amount)). Leave it out and there is nothing to match.

Each violation throws an `InvalidRefundException`. A transaction that reports no currency can't be refunded through PluginCore: the request throws a `TransactionException` and nothing is sent.

### When Line Items Don't Add Up to the Amount

This only concerns a refund that passes an `amount` together with line items. Leave the amount out and the question never comes up.

When the amount matches the sum of the line items, the refund is sent with its line items. When it doesn't, by any amount, even a single cent, the amount and the line items disagree, and only you know which one is right:

- **By default, the refund is rejected** with an `InvalidRefundException` that gives both values.
- **With `allowAmountOnlyFallback: true`**, the amount wins: the refund is sent without line items, for exactly the amount you gave, and a warning is logged with both values and the gap.

Every other rule above applies first, in both cases. A request with an unknown line, a negative or too large quantity, an amount above what is left or a negative total left behind is rejected, and never sent as an amount-only refund.

**Allow the fallback when the amount to refund comes from your shop's own document**, such as a credit note that also refunds shipping or fees that are not line items. A credit note returns 2 of 3 mugs (a line of 3 for 10.00, so the mugs are worth 6.67) and also gives back 2.00 of shipping: the customer must get exactly 8.67.

```php
$context = new RefundContext(
    transactionId: 123,
    amount: 8.67, // the credit note's total: 6.67 for the mugs + 2.00 shipping
    merchantReference: 'credit-note-2001',
    type: Type::MERCHANT_INITIATED_ONLINE,
    externalId: 'credit-note-2001',
    lineItems: new RefundLineItemCollection(
        new RefundLineItem(uniqueId: 'mug', returnedQuantity: 2),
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

- [refund_lifecycle_and_amount.php](../examples/3-Post-Payment/refund_lifecycle_and_amount.php): Rejects an amount above what is left, gives money back on one item, refunds the remaining balance and retries that refund, then lists the refunds, reads one back by its ID and shows what is still refundable (see [Step 2](#step-2-creating-the-refund) and [Step 3](#step-3-handling--tracking-refunds)).
- [refund_quantity_and_stock.php](../examples/3-Post-Payment/refund_quantity_and_stock.php): Lists what is refundable, shows the amount before refunding, then returns one unit at the price paid, another for less after a restocking fee, and a different product whose discount share changed because of that fee (see [Refunding Line Items](#refunding-line-items) and [Discounts](#discounts)).
- [refund_amount_only_fallback.php](../examples/3-Post-Payment/refund_amount_only_fallback.php): Walks through credit notes on one transaction that also refund shipping: rejected by default, a unit refunded without an amount (with its line item), and the other unit plus shipping refunded as amount-only with the fallback allowed (see [When Line Items Don't Add Up to the Amount](#when-line-items-dont-add-up-to-the-amount)).
- [download_documents.php](../examples/3-Post-Payment/download_documents.php): Downloads the credit note of a refund, along with the transaction's invoice and packing slip.
