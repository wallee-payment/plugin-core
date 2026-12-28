# Chapter 2: Checkout Flows

The customer-facing half of the integration: showing a customer their payment options, creating a transaction, and getting it authorized.

There are two flows. In the **standard checkout**, the customer fills in the shop's checkout form and pays on a payment form. In **Express Checkout**, the customer pays from the cart or product page with a wallet, which supplies the address. Both end in an ordinary transaction, so [Chapter 3](../3-Post-Payment/README.md) and [Chapter 4](../4-Background-Tasks/README.md) apply to either.

By the end of this chapter you can take a cart, turn it into a transaction, render a payment form in whichever integration mode you have chosen, and read back what actually happened.

## Contents

### 2.1 Standard Checkout

- **[Payment Method](StandardCheckout/PaymentMethod.md)** — Retrieving the payment methods a merchant has configured, and synchronizing them into your own storage.
- **[Checkout](StandardCheckout/Checkout.md)** — The stateless, resilient transaction engine that lets customers navigate back and forth without creating duplicates.
- **[Checkout Architecture](StandardCheckout/ARCHITECTURE.md)** — The design behind the engine: the ports-and-adapters split, the upsert flow, and why integration mode is abstracted away.
- **[Charge](StandardCheckout/Charge.md)** — Applying a transaction's charge flow, and reading back the charge attempt with the labels the payment processor reported.
- **[Token](StandardCheckout/Token.md)** — Saved payment credentials, their versions, and the tokenization modes that must be set at checkout for a token to exist at all.

### 2.2 Express Checkout

- **[Express Checkout](ExpressCheckout/ExpressCheckout.md)** — Paying from the cart with a wallet: the session phase, the shipping callback, and the reconciliation that guards it.
- **[Express Checkout Architecture](ExpressCheckout/ARCHITECTURE.md)** — The design behind it: why the session phase is separate from the transaction, why reconciliation is mandatory, and why the shipping callback must not write anything.

## Examples

Runnable scripts for this chapter live in [`examples/2-Checkout-Flows/`](../examples/2-Checkout-Flows/), split like the chapter:

- [`StandardCheckout/`](../examples/2-Checkout-Flows/StandardCheckout/README.md) — numbered as a single walkthrough from listing payment methods through to inspecting a completed transaction. Start at [`1_list_payment_methods.php`](../examples/2-Checkout-Flows/StandardCheckout/1_list_payment_methods.php) and follow the numbers.
- [`ExpressCheckout/`](../examples/2-Checkout-Flows/ExpressCheckout/README.md) — the Express Checkout adapters, offline scripts that exercise them, and a live shop that runs the whole flow.

---

[← Chapter 1: Getting Started](../1-Getting-Started/README.md) · [Documentation index](../README.md) · [Chapter 3: Post-Payment →](../3-Post-Payment/README.md)
