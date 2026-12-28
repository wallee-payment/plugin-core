# Transaction Invoice (Reading the Captured Reality)

The **Invoice** sub-domain (`Transaction\Invoice`) gives shop plugins read-only access to the invoice generated for a transaction. It lives under the Completion feature because the invoice is the direct outcome of a capture.

## Why it exists

A `Transaction` represents the payment **promise**: the cart as it looked when the customer checked out. The `Invoice` represents the **captured reality**: the line items and amounts that were actually invoiced (and possibly adjusted) during completion.

Shop plugins should use the invoice — not the original transaction — to:

* Calculate **accurate refundable line items** (partial captures reduce what is refundable).
* Check **capture states** (`PAID`, `OPEN`, `DERECOGNIZED`, ...) before enabling order actions.

## Key Components (`Wallee\PluginCore\Transaction\Invoice`)

* **`Invoice`**: Read-only DTO — `id`, `linkedSpaceId`, `linkedTransactionId`, `state`, `amount`, `taxAmount`, `outstandingAmount`, `lineItems` (a `LineItemCollection` of the standard `LineItem` domain objects), and the `createdOn`/`dueOn`/`paidOn` timestamps.
* **`State`**: Strict enum of the invoice lifecycle: `CREATE`, `OPEN`, `OVERDUE`, `CANCELED`, `PAID`, `DERECOGNIZED`, `NOT_APPLICABLE` (with a full transition map). An invoice in a state this library does not know yet is reported as `CREATE`, so it never counts as paid, and a warning with the reported state is logged.
* **`InvoiceSearchCriteria`**: Filter/sort/limit DTO for searches.
* **`InvoiceService`**: The entry point consumers use — `find()`, `get()` and `search()`.
* **`InvoiceGatewayInterface`**: Connects `InvoiceService` to the API. Pass it in when you create the service, then use the service for every call.

> **Note:** Invoice amounts are expressed in the transaction's currency; the invoice itself carries no currency field.

## Service Methods

`InvoiceService` follows the core naming conventions:

| Method | Behavior |
|---|---|
| `get(int $spaceId, int $invoiceId): Invoice` | Returns the invoice, **throws** `InvoiceException` if it cannot be read. |
| `find(int $spaceId, int $invoiceId): ?Invoice` | Returns the invoice or **`null`** when it does not exist. |
| `search(int $spaceId, InvoiceSearchCriteria $criteria): InvoiceCollection` | Returns a collection matching the criteria. |

All methods throw an `InvoiceException` when the request fails.

## Finding the invoice for a transaction

The invoice is linked to its transaction through the completion. Search with the
`completion.lineItemVersion.transaction.id` field:

```php
$criteria = new InvoiceSearchCriteria(
    limit: 1,
    filters: ['completion.lineItemVersion.transaction.id' => $transactionId],
);
$invoice = $invoiceService->search($spaceId, $criteria)->first();
```

A plain `'field' => value` entry matches on equality, ignoring upper and lower case. For other comparisons, add a `SearchFilter`; every filter must match. For example, to leave out a canceled invoice:

```php
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;

$criteria = new InvoiceSearchCriteria(
    limit: 1,
    filters: [
        'completion.lineItemVersion.transaction.id' => $transactionId,
        new SearchFilter('state', SearchOperator::NOT_EQUALS, 'CANCELED'),
    ],
);
```

The operators, and how dates are compared, are listed under [Searching Transactions](../2-Checkout-Flows/StandardCheckout/Checkout.md#searching-transactions).

## Example

See [fetch_invoice.php](../examples/3-Post-Payment/fetch_invoice.php) for a working CLI script that locates the invoice of a transaction, prints its state and amounts, and iterates the invoiced line items.

## Used by Refunds

`RefundService` checks refunds against what is left on the transaction, and `getRefundableAmount()` and `getRefundableLineItems()` return it, so callers never have to reason about invoices directly. What is left is the first of:

1. the line items after the latest refund that has not failed (pending ones included);
2. the line items of the transaction's invoice that is not canceled, which after a partial capture holds only what was captured;
3. the transaction's line items.

`RefundService` therefore needs an `InvoiceService`. See the **[Refund documentation](Refund.md)** for how a partial refund is valued.
