# Webhook Architecture & Best Practices

This document details the architecture of the `plugin-core` webhook system. It is designed to handle **high-concurrency** environments, **out-of-order** delivery, and **distributed race conditions** inherent in payment gateway integrations.

---

## 1. The Core Philosophy: "Catch-Up" Logic

The fundamental problem with **webhook invocations** is that they are asynchronous and unreliable. A shop might receive a `FULFILL` invocation before an `AUTHORIZED` invocation due to network latency or retry logic.

`plugin-core` solves this using a **State Machine "Catch-Up" loop**:

1. **Resolve the Verified State:** It obtains the authoritative state (e.g., `FULFILL`) — from the webhook payload when its signature verifies, otherwise by reading it from the Wallee API. See [Webhook Processor](Webhook-Processor.md#the-key-idea-state-driven-not-event-driven).
2. **Fetch Local State:** It looks up the *last processed state* locally (e.g., `CREATE`).
3. **Calculate Path:** It determines the transition path: `[PENDING -> AUTHORIZED -> FULFILL]`.
4. **Execute Loop:** It executes the commands for **every step** in that path, in order.

States outside the main path are caught up the same way. `DECLINE` can only follow `COMPLETED`, so a shop whose last processed state is `AUTHORIZED` runs `[COMPLETED -> DECLINE]`.

**Why?** This guarantees that the shop's data always reaches the correct final state and triggers all necessary side effects (emails, invoices), even if intermediate invocations were lost or arrived out of order.

The states above are a `Transaction`'s, but the loop is entity-agnostic: a `Refund`, `DeliveryIndication`, `ManualTask` or any other webhook entity runs through the same path calculation against its own state machine.

> **Reference:** For a visual representation of the transaction states, see the [official Wallee Transaction Process documentation](https://app-wallee.com/en-us/doc/payment/transaction-process#_transaction_states).

### 1.1 State Resolution (payload-first)

Portal webhooks carry the entity's verified state in the payload, so `DefaultStateFetcher` resolves it **without any call back to the Portal**:

1. Read the `x-signature` header.
2. Validate the raw body via `WebhookEncryptionKeysService::isContentValid()`.
3. On success, take `state` straight from the payload body.
4. On an invalid signature, **throw** — never fall through to trusting an unverified payload.

An unsigned payload falls back to reading the state from the API. That path is **legacy**: it exists only for spaces not yet sending signed webhooks, and is the sole remaining synchronous Portal dependency in webhook processing.

> **The signature is load-bearing.** In the payload-first path, signature validation is the *only* barrier between a forged webhook and a state change on a real order — the API read previously acted as implicit defence-in-depth. Signature verification must never be made optional, skipped in "debug" modes, or bypassed by configuration.

### 1.2 State origin and the catch-up loop are independent

Resolving the state from the payload replaces **one input**. It does not simplify or remove the loop, because the two answer different questions:

| | Answers | Source |
|---|---|---|
| State resolution | *Where is the entity now?* | The Portal (payload, or legacy API read) |
| Catch-up loop | *Which states have **we** already processed?* | Local `getLastProcessedState()` |

No payload can answer the second question — the Portal does not know which states this shop has recorded. The loop therefore remains responsible for **gap replay** (running commands for states whose webhooks never arrived), **stale rejection** (ignoring an `AUTHORIZED` that arrives after `FULFILL`, so a fulfilled order is never walked backwards), and **duplicate suppression**.

---

## 2. Concurrency Control (Locking)

When high-volume transactions occur, multiple invocations (e.g., `Authorized`, `Invoice`, `Fulfill`) can arrive at the exact same millisecond. Without locking, this leads to data corruption, duplicate orders, or database deadlocks.

To prevent this, `plugin-core` orchestrates a strict locking lifecycle via the `WebhookLifecycleHandler`.

### Stage 1: The Entity Lock (Deduplication)

* **Target:** The specific webhook entity (e.g., `Transaction_123`).
* **Purpose:** Prevents two processes from handling the exact same event at once.
* **Behavior:** If Process A is handling `Transaction_123`, Process B waits. When Process B finally runs, it checks the database, sees `Transaction_123` is already up-to-date, and skips.

---

### Stage 2: The Resource Lock (Shared Resources)

* **Target:** The shop resource being modified (e.g., `Order_999`).
* **Purpose:** Prevents different *types* of webhook invocations (e.g., `Transaction` vs. `DeliveryIndication`) from modifying the same Order simultaneously.
* **Behavior:** Even if they are different entities, if they update the same Order, they must wait in line.

> **Implementation Example:** See [src/MyExampleLifecycleHandler.php](../examples/4-Background-Tasks/webhook-processor/src/MyExampleLifecycleHandler.php) for a reference implementation of `getLockableResources` used to define these locks.

---

## 3. Persistence & Atomicity

Each step of the catch-up loop runs as `preProcess()` → *Command* → `postProcess()`, with the processor calling those hooks on your lifecycle handler:

1. **Pre-Process:** Acquires locks and re-checks the state (to skip duplicates). Return `false` to skip the step, except for an entity registered to [notify on every change](Webhook-Processor.md#changes-without-a-new-state-setnotifyeverychange), whose state is expected to repeat.
2. **Execute:** Runs the business logic Command.
3. **Post-Process:** Records the new state in your `webhook_progress` table and releases locks.

> **Terminology:** "transaction" below means a **database** transaction in your shop, not a Wallee `Transaction` (the payment entity). They are unrelated, and a webhook for any entity type — `Refund`, `DeliveryIndication`, `ManualTask` — needs the same database-level atomicity.

The processor does not open a database transaction itself — `DefaultWebhookLifecycleHandler` only locks and unlocks. Making a step atomic is your handler's job: override `preProcess()`/`postProcess()` to begin and commit a database transaction around it (always calling `parent`, so the locking still runs).

**Critical Rule:** The `webhook_progress` table is the source of truth for `plugin-core`. It must be updated atomically with the business logic — if the command succeeds but recording the state does not, the step is replayed on the next delivery.

---

## 4. Failure Handling & Retries

Any exception thrown during a step triggers the same recovery path: the processor calls `onFailure()` — which releases the locks, and rolls back a database transaction if your handler opened one — and re-throws a `CommandException`. The entry-point controller should translate this into a **5xx response**, which instructs the Wallee Portal to redeliver the webhook later.

### Retryable Failures (Expected Contention)

Not every failure is a defect. Under concurrent deliveries, a lock acquisition can legitimately time out — the Wallee Portal retry will succeed on the next attempt. Throwing a generic exception in that situation floods the logs with `error` entries for a self-healing state.

To signal this, throw a `RetryableWebhookException` (from `preProcess()` or a `Command`):

```php
use Wallee\PluginCore\Webhook\Exception\RetryableWebhookException;

if (!$this->lockService->acquire($resourceId, timeoutSeconds: 5)) {
    throw new RetryableWebhookException('Lock contention: resource is busy, the retry will recover.');
}
```

The processor performs the exact same recovery (rollback, lock release, `CommandException` → 5xx retry), but logs at **info** severity instead of **error**, keeping the logs free of false alarms.

---

## 5. Data Integrity & State Precedence

Locking ensures commands run one at a time, but it does not guarantee the *order* in which they run. A `Delivery Indication` (forcing Manual Review) might arrive milliseconds *after* a `Capture` command (forcing Processing).

To prevent valid data from being overwritten, Commands must implement **State Precedence**.

### The "Safe Update" Pattern

A Command must never blindly overwrite the status of a resource. It must check the current state of the resource (loaded freshly from the database) and verify that the new state is "compatible" with the existing one.

**The Priority Hierarchy (Example):**

1. **Final States** (Closed, Canceled) - *Highest Priority (Immutable)*
2. **Review States** (Manual Check Required) - *High Priority*
3. **Process States** (Processing, Authorized) - *Standard Priority*

**The Rule:**
A Standard Priority command (like `Authorized`) **must not** overwrite a High Priority state (like `Manual Check`).

* **Scenario:** If an Order is in `Manual Check`, and the `Authorized` command runs:
  * **Incorrect:** Overwrite status to `Processing`. (The merchant loses the review flag).
  * **Correct:** Record the authorization transaction, but **skip** the status update.

* **Implementation Example**: See [src/Transaction/TransactionListener.php](../examples/4-Background-Tasks/webhook-processor/src/Transaction/TransactionListener.php) for a reference implementation of this safety check.

---

## 6. Implementation Checklist

To implement `plugin-core` in a new shop system:

* [ ] **Database:** Create a `webhook_progress` table with columns `(entity_id, entity_type, last_processed_state)`.
* [ ] **Lifecycle Handler:** Create a base handler extending `DefaultWebhookLifecycleHandler`.
  * [ ] Implement `getLastProcessedState`.
  * [ ] Implement `getLockableResources` (returning both Entity and Resource lock IDs).
  * [ ] Implement `doAcquireLock` / `doReleaseLock`.
  * [ ] Implement `preProcess` (start a database transaction) / `postProcess` (commit it & update the table).
* [ ] **Commands:** Write simple commands.
  * [ ] Use traits for data loading.
  * [ ] Use the **Safe Update Pattern** (Fresh Load + State Precedence) to prevent overwriting critical statuses.
* [ ] **Wiring:** Configure the `WebhookProcessor` with your handler.
