# Transaction Completion

**Completion** finalizes an authorized transaction, moving it from `AUTHORIZED` to a terminal state, in one of two ways:

1. **Capture** — collect the funds, typically when goods are shipped.
2. **Void** — cancel the transaction instead.

## Key Components

- **TransactionCompletionService**: The entry point — `capture()` (full or partial, via `CaptureRequest`), `void()`, the reads `find()` / `get()` for one completion and `getCompletions()` / `getVoids()` for a whole transaction, and `canComplete()` to test whether either is possible.
- **TransactionService**: `updateLineItems()` replaces the line items of an authorized transaction and returns a `TransactionLineItemVersion` with the `state` and new `amount`.
- **CaptureRequest**: Describes a partial capture — the `LineItemCollection` being captured now, an `isFinal` flag, and optional `externalId`/`merchantReference` metadata.
- **TransactionCompletionGatewayInterface**: Connects `TransactionCompletionService` to the API. Pass it in when you create the service, then use the service for every call.
- **TransactionCompletion**: The result — `id`, the linked transaction ID, `state` (`SUCCESSFUL`, `PENDING`, `FAILED`, ...), the line items involved and the `labels`.
- **TransactionVoid**: The result of a void — `id`, the linked transaction ID, `state` and the `labels`.

## Capturing a Transaction

```php
$completion = $completionService->capture($spaceId, $transactionId);

// No exception does not imply success — always inspect the state.
echo $completion->state->value;                      // SUCCESSFUL, FAILED, PENDING, SCHEDULED
echo $completion->failureReason?->localize('en-US'); // set when the gateway reported one
```

👉 **See this in action:** [capture.php](../examples/3-Post-Payment/capture.php)

## Voiding a Transaction

```php
$void = $completionService->void($spaceId, $transactionId);

echo $void->state->value;
echo $void->failureReason?->localize('en-US');
```

👉 **See this in action:** [void.php](../examples/3-Post-Payment/void.php)

## Changing the Order Before the Capture

A merchant may change an order that is already authorized, for example by removing an item that is out of stock. Send the new line items before capturing, so that the customer pays for the changed order and the invoice lists the right items:

```php
$version = $transactionService->updateLineItems(
    $spaceId,
    $transactionId,
    $lineItems,   // the complete new list, not only the differences
    30.00,        // the order's new total, including tax
);

if ($version->state === LineItemVersionState::SUCCESSFUL) {
    $completion = $completionService->capture($spaceId, $transactionId); // captures 30.00
}
```

Items can be removed, changed, replaced or added. Build them as you do at checkout: a small rounding difference between the items and the total is corrected in the same way.

- **When:** while the transaction is `AUTHORIZED`, as often as needed until the first capture or void. Before that, while the transaction is `PENDING`, change the items with [`upsert()`](../2-Checkout-Flows/StandardCheckout/Checkout.md). Don't use `upsert()` for an authorized transaction: it would create a new one.
- **How much:** the new total can't be higher than the highest amount authorized so far. Some payment methods allow a higher one. A total that is too high is rejected with a `TransactionException`.
- **State:** a change within the authorized amount usually applies at once. With any other state than `SUCCESSFUL`, the new items don't apply, or not yet. While a change is `PENDING`, captures and voids are rejected, so try again later.

Use a [partial capture](#partial-captures) instead when the order stays the same and only a part of it ships now.

👉 **See this in action:** [change_line_items.php](../examples/3-Post-Payment/change_line_items.php)

## Partial Captures

Pass a `CaptureRequest` as `capture()`'s optional third argument to capture specific line items instead of the full authorized amount, e.g. when a shipment only fulfills part of an order:

```php
$request = new CaptureRequest(
    lineItems: new LineItemCollection($item),           // what is captured right now
    isFinal: false,                                     // keep the rest capturable, if the payment method allows it
    externalId: "capture-{$transactionId}-shipment-1",  // idempotency key, required
);
```

A capture line item needs only `uniqueId`, `quantity` and `amountIncludingTax` set — nothing else is transmitted. The captured amount may be **less** than the line item's authorized value: that is what makes the capture partial. Omit `$request` (or pass one with an empty `LineItemCollection`) for a full capture instead.

> [!IMPORTANT]
> A capture requires the transaction to be `AUTHORIZED`. Most payment methods allow only **one capture** per transaction: there, every capture is final, whatever `isFinal` says, and what it leaves out can no longer be captured. Only when the payment method allows several captures does a capture with `isFinal: false` keep the transaction `AUTHORIZED` for the next one. Ask `$completionService->canComplete($transaction)` before capturing:
>
> ```php
> if ($completionService->canComplete($transaction)) {
>     $completion = $completionService->capture($spaceId, $transaction->id, $request);
> }
> ```
>
> A partial capture of a transaction that has already been captured throws a `TransactionException`, because nothing was captured for it. A full capture of such a transaction returns the earlier capture instead; its `lineItems` tell what was actually captured.

Note the asymmetry with refunds: `RefundService::getRefundableLineItems()` nets off what has already been refunded, but there is no capture-side equivalent. A transaction's `lineItems` describe what was *authorized*, not what is still capturable, so they do not shrink after a capture.

> [!IMPORTANT]
> `externalId` is required for a partial capture and is the API's **idempotency key**: repeating a capture with an external ID the API already knows returns the original capture rather than taking the money again, also when the transaction is no longer authorized. The completion's `externalId` holds the value it was created with. Derive it from something stable on your side — a shipment ID, say — never from a fresh random value per attempt, or a retry after a timeout will capture twice. Constructing a partial `CaptureRequest` without one throws `\InvalidArgumentException` before any API call.

👉 **See this in action:** [partial_capture.php](../examples/3-Post-Payment/partial_capture.php)

## Reading a Completion

Completions are processed **asynchronously**: `capture()` may return a completion that is still `PENDING`, with the Wallee Portal reporting the final outcome later via a `TransactionCompletion` webhook — see [Webhook Processor](../4-Background-Tasks/Webhook-Processor.md). The webhook payload carries the completion ID; read the completion back through the service to verify the actual state rather than trusting the payload:

```php
// find(): returns null when the completion does not exist (404).
$completion = $completionService->find($spaceId, $completionId);

// get(): throws a CompletionException when it cannot be read.
$completion = $completionService->get($spaceId, $completionId);
```

👉 **See this in action:** [find_completion.php](../examples/3-Post-Payment/find_completion.php)

## Listing Completions and Voids

To show the captures and voids of an order, for example on its admin page, read them by transaction ID:

```php
foreach ($completionService->getCompletions($spaceId, $transactionId) as $completion) {
    echo "Completion #{$completion->id}: {$completion->state->value}";
}

foreach ($completionService->getVoids($spaceId, $transactionId) as $void) {
    echo "Void #{$void->id}: {$void->state->value}";
}
```

Both lists start with the oldest entry and are empty when there is nothing to show. They include failed and pending attempts, so check the `state` before counting an entry as captured or voided.

Each entry also has `labels`, the details the payment provider reported. A label carries its `content` and a `descriptorId`; see [Global Data](../1-Getting-Started/GlobalData.md) to look up its name.

👉 **See this in action:** [list_completions_and_voids.php](../examples/3-Post-Payment/list_completions_and_voids.php)

Reading the invoice a capture produced is covered separately — see [Invoice](Invoice.md).

## State Capability Predicates

Rather than hardcoding state comparisons, `Transaction\State` and `Transaction\Invoice\State` expose capability predicates that answer common business questions directly:

```php
if ($transaction->state->isPaidLike()) {
    // AUTHORIZED, COMPLETED or FULFILL: money is secured.
    // Ship only once the transaction is FULFILL.
}

$transaction->state->allowsInvoiceManipulation(); // AUTHORIZED only
```

Every capture creates an invoice. Before requesting a capture, check the transaction's most recent invoice, so the same order is not captured twice:

```php
if ($invoice->state->blocksCapture()) {
    // OPEN or OVERDUE: a capture already went through and its invoice awaits payment.
    // Don't request another one for the same order.
}
```

This is a safeguard for your shop: the Wallee Portal does not refuse a capture because of an invoice. It does refuse one while a line item change or a void is still pending.

See [Document](Document.md) for the download-related predicates (`isInvoiceDownloadAllowed()`, `isPackingSlipDownloadAllowed()`).

## Flow Diagrams

**Capture:**

```mermaid
sequenceDiagram
    participant Admin
    participant ShopBackend
    participant PluginCore
    participant WalleeAPI

    Admin->>ShopBackend: Clicks "Ship/Capture"
    ShopBackend->>PluginCore: capture(spaceId, transactionId)
    PluginCore->>WalleeAPI: completeOnline(spaceId, transactionId)
    WalleeAPI-->>PluginCore: SDK TransactionCompletion
    PluginCore-->>ShopBackend: Domain TransactionCompletion
    ShopBackend-->>Admin: Show Success Message
```

**Void:**

```mermaid
sequenceDiagram
    participant Admin
    participant ShopBackend
    participant PluginCore
    participant WalleeAPI

    Admin->>ShopBackend: Clicks "Cancel/Void"
    ShopBackend->>PluginCore: void(spaceId, transactionId)
    PluginCore->>WalleeAPI: void(spaceId, transactionId)
    WalleeAPI-->>PluginCore: Updated Transaction State
    PluginCore-->>ShopBackend: Void State
    ShopBackend-->>Admin: Show Success Message
```
