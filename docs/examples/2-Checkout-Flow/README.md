# Checkout Engine Demo

This directory contains a set of scripts to demonstrate the **Checkout Engine** workflow. It simulates a user starting a checkout, modifying their cart, and finally retrieving a payment link.

## Prerequisites

1.  **Dependencies:** Ensure you have run `composer install` in the root of the project.
2.  **Credentials:** You need a Wallee Space ID, User ID, and API Secret.

## Setup

Export your credentials as environment variables in your terminal:

```bash
export PLUGINCORE_DEMO_SPACE_ID=12345
export PLUGINCORE_DEMO_USER_ID=98765
export PLUGINCORE_DEMO_API_SECRET='your-api-secret-key'
```

```fish
set -x PLUGINCORE_DEMO_SPACE_ID 12345
set -x PLUGINCORE_DEMO_USER_ID 98765
set -x PLUGINCORE_DEMO_API_SECRET 'your-api-secret-key'
```

## Running the Demo

The demo consists of four sequential steps. Run them in order:

### Step 1: Start Checkout
Creates a fresh transaction for a simulated cart. It initializes a local `session.json` file to store the Transaction ID.

```bash
php 3_start_checkout.php
```

### Step 2: Modify Cart (Optional)
Simulates a user updating their cart (changing quantities, adding items). This demonstrates that the Transaction ID remains constant throughout the session.

```bash
php 4_modify_cart.php
```

### Step 3: Confirm Checkout
You can choose from multiple integration modes to finalize the payment. Each script confirms the transaction, as a shop does when the customer places the order. A prints the payment page's URL, and B–D generate a simulation HTML file that you can open in your browser.

#### A. Payment Page (Redirect)
The simplest integration mode: redirects the user directly to the Wallee payment page.
```bash
php 5_confirm_payment_page.php
```

#### B. IFrame Integration (Standard SSR)
Generates a full HTML block (UI elements + JS) suitable for traditional server-side rendered pages.
```bash
php 5_confirm_iframe.php
```

#### C. Lightbox Integration
Generates a button and the JS logic to trigger a checkout lightbox.
```bash
php 5_confirm_lightbox.php
```

#### D. Custom UI / Reactive Integration (New)
Demonstrates the use of `renderJs()` and `getMetadata()` to build a custom checkout UI, including **CSP nonce** support.
```bash
php 5_confirm_custom_ui.php
```

#### E. Confirmation Without a Payment Form
For backend/MOTO orders and other flows where the customer sees no payment form. Only confirms the transaction and prints the result to the console.
```bash
php 5_confirm_manual.php [transaction_id]
```

### Step 4: Inspect the Context Used
Reads the transaction back and prints the environment (space view, language) and payment method (configuration, connector, icon) it was actually processed with — the immutable snapshots an order page or receipt should display. Run it after paying via one of the Step 3 scripts, otherwise no payment method has been selected yet.

```bash
php 6_transaction_context.php [transaction_id]
```

### Two Lines With the Same ID
Creates a transaction whose cart has the same product on two lines, both with the shop's ID `TSHIRT-RED`, and prints the IDs the transaction was created with.

```bash
php unique_line_item_ids.php
```

### Skip Unchanged Updates
Upserts the same checkout twice, then with a changed quantity, then as the placed order, and prints the transaction's version after each step: it stays the same when the update is skipped.

```bash
php skip_unchanged_update.php
```

### Privacy Mode
Creates a transaction in privacy mode with the country only, then sends the full data when the order is placed, and prints what the transaction holds after each step.

```bash
php privacy_mode.php
```

### A Coupon on a Cart With Two VAT Rates
Creates a transaction whose 10.00 CHF coupon is split into one discount line per VAT rate, prints the discount lines with their taxes, then the IDs and amounts the transaction was created with.

```bash
php cart_discount.php
```

### Step 5: Show Why a Payment Failed
Prints the message your failure page should show the customer, in the given locale, or a default when the Wallee Portal provides none. Run it after failing a payment in one of the Step 3 scripts.

```bash
php 8_show_failure_message.php [transaction_id] [--locale=de-DE]
```


---

## Testing the Simulations

Due to browser security restrictions (CORS), opening the generated `.html` files via the `file://` protocol will fail. You must run a local web server:

1.  Start the server from the project root:
    ```bash
    php -S localhost:8000
    ```
2.  Open the generated URL provided by the script (e.g., `http://localhost:8000/checkout_simulation_iframe_123.html`).
