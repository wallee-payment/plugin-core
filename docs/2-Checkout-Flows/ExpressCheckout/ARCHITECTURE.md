# Express Checkout Architecture

This document explains how Express Checkout works in `PluginCore`. How to integrate it is in the [Express Checkout guide](ExpressCheckout.md).

Express Checkout lets a customer pay from a product or cart page with a wallet button, without the shop's checkout form. The delivery address comes from the wallet rather than from the shop. That reverses the usual data flow, which is why Express Checkout does not reuse the standard checkout.

## Who owns what

| Concern | Owner |
|---|---|
| Creating, reading and processing the session | PluginCore |
| The shipping callback contract and reconciliation | PluginCore |
| Routes, storage of the session correlation, the order | Shop plugin |
| Shipping rates for an address | Shop plugin |
| The wallet buttons | The Wallee Portal's widget script, embedded by `ExpressCheckoutRenderService` |
| Which wallets are offered | The space configuration in the Wallee Portal |

PluginCore never names a wallet, so offering another wallet needs no PluginCore change.

## Two phases

```
   ┌─────────────── SESSION PHASE ───────────────┐  ┌──── TRANSACTION PHASE ────┐
   create ──► widget ──► shipping callback ──► approve ──► process ──► redirect ──► webhook
                                                              ▼
                                                   Transaction is created here
```

Before processing, only a session exists: no transaction, no webhook, nothing charged. This phase is what Express Checkout adds.

After processing, a normal transaction exists and everything PluginCore already does applies: the transaction states, the webhook processor, invoices, refunds and voids. A declined card is an ordinary failed transaction; an abandoned wallet is a session that is never processed.

## The flow

1. The page renders the widget container. When it scrolls into view, the rendered script asks the shop's session endpoint for a session.
2. The shop maps its cart into an `ExpressCheckoutContext` and calls `createSession()`. PluginCore generates the session UUID, adds it to the shop's redirect and callback URLs, creates the session, and stores the UUID-to-session correlation before returning.
3. The script loads the wallet buttons with the session token.
4. Each address the customer picks in the wallet makes the Wallee Portal call the shop's shipping callback. `ShippingCallbackHandler` resolves the UUID and asks the shop's shipping provider for options.
5. After approval, the customer's browser returns to the shop's redirect URL, and the shop calls `processApproval()`. Inside it, PluginCore reads the session, has the shop provision the order, reconciles the two, processes the session, reads it again for the transaction ID, and links them.
6. The shop redirects the browser to the returned URL. The transaction webhook decides the outcome.

## How it behaves

**PluginCore generates the session UUID.** The shipping callback has no signature, so the unguessable UUID in its URL is its only protection. Generating it once, with a CSPRNG, keeps every shop plugin from getting this wrong on its own.

**The callback is side-effect free, fast and rate-limited.** The Portal may call it many times for one session, so it only calculates and returns: no stock reservation, no draft order, no cart change. The customer is waiting in the wallet, so the provider must answer quickly and fall back to a default rate rather than run long. It is public and unauthenticated, so the shop rate-limits the route. A decline such as "we don't ship there" is an HTTP 200 answer, not an error: an error status breaks the wallet instead of declining gracefully.

**Reconciliation is mandatory and inside the service.** A customer can approve while the shipping callback's answer is still on its way, so the session may carry an amount the shop did not expect. `processApproval()` therefore reads the session immediately before processing and compares it with what the shop's provisioning says the order should cost. There is no flag, parameter or subclass that skips it. The comparison covers the currency, the shipping line the Portal added for the chosen option, and the total against the session's `authorizationAmount`. The session read returns no line items, so the items themselves are not compared.

**The merchant reference is the shop's own order ID.** It must be deterministic, so a refreshed browser cannot create a second order, and the webhook can find the order by it even before the session is linked to the transaction.

**No resume.** The session has no expiry the shop can read and no webhook for abandonment, so a stored session cannot be trusted later. Every widget load creates a new session, and a cart that changes on the page needs one too: the rendered script provides `window.ExpressCheckoutWidget.reload(containerId)` for that.

**No state machine for sessions.** `State` mirrors the Portal's session states for reading only. Transitions happen inside the wallet and the Portal, which PluginCore cannot observe.

**No line-item adjustment.** Unlike a transaction, a session gets no adjustment line when its items don't add up: the Portal owns the lines once the wallet flow starts. The cart is sent rounded to the currency, and reconciliation catches a mismatch rather than patching it.

**Widget failures stay quiet.** When the widget fails or the session endpoint does, the container is hidden and the error is written to the browser console. Standard checkout stays on the page; no message is shown to the customer.

**The page carries no session value.** The render methods take only the shop's session endpoint; the token reaches the browser through `renderSessionResponse()`. The session UUID, the session ID and the cart have no way onto the page.

**Processing never charges by itself.** An approved session is charged only when it is processed, so every failure before processing is a lost sale, never a wrong charge.

## Related documentation

- [Express Checkout guide](ExpressCheckout.md) — the integration, step by step
- [Checkout Architecture](../StandardCheckout/ARCHITECTURE.md) — the standard checkout
- [Webhook Architecture](../../4-Background-Tasks/Webhook-Processor-ARCHITECTURE.md) — what takes over after processing
