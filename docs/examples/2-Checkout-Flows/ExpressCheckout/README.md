# Express Checkout Examples

The examples for [Express Checkout](../../../2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md): the adapters a shop plugin implements, offline scripts that exercise them, and a live shop that runs the whole flow against the Wallee Portal. Run the commands below from this directory.

## Express Checkout adapters

The files in this directory are not all scripts to run — three of them are
reference implementations of the ports a shop plugin must provide for
[Express Checkout](../../../2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md). Read them as documentation with a
compiler attached; each is built around the mistake its port invites.

| File | Port | The mistake it is written to prevent |
|---|---|---|
| [`ExampleSessionPersistenceAdapter.php`](ExampleSessionPersistenceAdapter.php) | `SessionPersistenceInterface` | Deferring the write, or treating an unknown UUID as a server error |
| [`ExampleShippingOptionsProvider.php`](ExampleShippingOptionsProvider.php) | `ShippingOptionsProviderInterface` | Writing to stock, carts or draft orders inside a callback that fires repeatedly |
| [`ExamplePlatformOrderProvisioner.php`](ExamplePlatformOrderProvisioner.php) | `OrderProvisioningProviderInterface` | Rebuilding the expected total without the shipping line the wallet added |

They need no credentials and touch no API, so they can be read, copied and stepped through
offline. To see all three exercised in order — session created, address changed twice, unknown
UUID rejected, order provisioned, transaction linked — run:

```bash
php express_checkout_ports.php
```

Its last section is worth the run on its own: it prints what the totals look like when the
provisioner forgets the shipping line the wallet added.

Where the widget goes on the page is a separate script:

```bash
php express_checkout_widget_template.php
```

It fills [`resources/express_checkout_cart_page.html`](resources/express_checkout_cart_page.html) —
a cart page with a placeholder above the standard checkout button — once with Express Checkout
switched on and once with it off, and writes both pages to the system temp directory. The second is the fallback
every shop must be happy with: an ordinary cart page with one button.

The rules these adapters teach are also executable: `tests/ExpressCheckout/Contract/` holds one
contract suite per port, written to be extended. Point one at your own adapter and it checks the
same rules against your implementation — see
[Checking your adapters against the contract](../../../2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md#checking-your-adapters-against-the-contract).

---

## Express Checkout live shop

[`live_shop/`](live_shop/) is a one-product shop running the whole
Express Checkout flow against the Wallee Portal, in the TEST authorization
environment, so nothing real is charged. It uses the three adapters above and the real gateway. A
panel next to the product shows each step as it happens, tagged with who did it: the browser, the
shop, PluginCore or the Portal.

It needs a space with Express Checkout and the Bogus Pay test wallet enabled (contact your merchant
account representative to enable them), and the Portal must be
able to reach the shop from the internet. Set, besides the usual credentials (see [Examples](../../../README.md#examples)):

| Variable | Value |
|---|---|
| `PLUGINCORE_DEMO_PUBLIC_URL` | The HTTPS URL at which your tunnel exposes the shop. Required. |
| `PLUGINCORE_DEMO_LOCAL_PORT` | The local port the shop listens on, `8000` unless set. Optional. |

Then start it:

```bash
cd live_shop && ./run.sh
```

`run.sh` starts PHP's built-in server and then [`tunnel.sh`](live_shop/tunnel.sh),
which opens an ngrok tunnel at `PLUGINCORE_DEMO_PUBLIC_URL`. Every ngrok account has a static
domain to use for it. For another provider, edit `tunnel.sh`: its header states what it must do and
shows a cloudflared alternative. Open the public URL, not `localhost`. The terminal then shows the shop's log
as it happens; the tunnel's goes to a file whose path `run.sh` prints.

On the page:

1. The product page shows no wallet button: the widget is in place but hidden.
2. **Show Express Checkout** reveals it. The widget then asks the shop for a session, and the log
   links to that session under Transactions → Express Checkout in the Portal.
3. Changing the quantity reloads the widget with a new session for the new cart, as a shop plugin
   must whenever the cart changes on the page. The log shows the new session request.
4. The wallet button opens Bogus Pay.
5. Each address chosen in the wallet makes the Portal ask the shop for delivery options. Germany is
   quoted EUR 4.99 or 12.50; Austria, Switzerland and France EUR 9.99 or 24.90; any other country is
   declined, with a message the wallet shows.
6. After approval the Portal sends the customer back. The shop rebuilds the order, PluginCore
   reconciles it with the session and processes it, and the customer lands on the order page, which
   links to the transaction in the Portal.

Every start clears the log and the stored sessions. The transaction webhook that settles the order
is not part of the shop.
