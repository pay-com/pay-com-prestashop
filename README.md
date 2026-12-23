# Pay.com Payments for PrestaShop

Take cards, Apple Pay, Google Pay, PayPal, bank payments and the other payment methods of your Pay.com account on
PrestaShop's own checkout. Card details are entered in frames hosted by Pay.com and never reach your server.

PrestaShop creates and validates the order before the customer pays. Your shop then confirms the payment with
Pay.com, server to server, before it marks the order paid.

## Requirements

| | Version |
|---|---|
| PrestaShop | 8.0 or later, including 9. Tested on 8.2 and 9.2 |
| PHP | 8.1 or later |

You also need a [Pay.com](https://pay.com) account, and HTTPS on the shop to take live payments.

The module works with the Classic and Hummingbird themes and with multistore.

## Install

1. Download `pay_com_payments-1.0.0.zip` from the
   [latest release](https://github.com/pay-com/pay-com-prestashop/releases/latest).
2. In the back office, go to **Modules** → **Module Manager** → **Upload a module** and upload the file. PrestaShop
   installs the module.

Use the release's zip. A copy of this repository works too, if its folder in `modules/` is named `pay_com_payments`.

To update, upload the new version's zip the same way, then click **Upgrade** in the **Module Manager** or run:

```bash
php bin/console prestashop:module upgrade pay_com_payments
```

## Set up

### 1. Create API keys

In the [Pay.com dashboard](https://dashboard.pay.com), go to **Developers** → **API keys** and create one key per
environment. A sandbox key starts with `sk-pay-com-sandbox-`, a live key with `sk-pay-com-live-`.

- Create the key for one workspace. A live key for several workspaces doesn't work with the plugin.
- A live key also needs network access: allow the public IP addresses your shop's server sends requests from.
- Give the key these permissions:

| Resource | Level |
|---|---|
| Payment sessions, Setup sessions | Write |
| Charges | Read |
| Holds, Refunds | Write |
| Payment methods, Payment method domains | Write |
| Customers, Merchants, Configuration sets | Read |

Pay.com shows the full key once, when you create it.

### 2. Enter the keys

Go to **Payment** → **Pay.com** in the back office menu. Under **API keys and webhook secrets**, paste the sandbox key
on the **Sandbox** row and the live key on the **Live** row, and click **Save** on each row. The module checks a key
with Pay.com before it saves it.

### 3. Add the webhook

In the Pay.com dashboard, add a webhook endpoint for each environment, with the **Webhook URL** shown on the module's
page:

```text
https://your-shop.example/module/pay_com_payments/webhook
```

Subscribe it to these events:

```text
payment_session.completed
payment_session.failed
charge.succeeded
charge.failed
charge.pending
charge.refunded
hold.requires_capture
hold.succeeded
hold.captured
hold.failed
hold.canceled
refund.succeeded
refund.failed
```

Paste the endpoint's signing secret into **Webhook signing secret** on the environment's row and click **Save**.

### 4. Set up the cron

The cron processes webhooks that wait or need another try, and checks open payments with Pay.com. Run it every minute
in one of these ways:

- Add the crontab line shown under **Cron** on the module's page:

  ```bash
  * * * * * curl -fsS -X POST -H 'X-Pay-Com-Cron-Token: <token>' https://your-shop.example/module/pay_com_payments/cron
  ```

- Run it on the server: `php modules/pay_com_payments/bin/cron.php`
- Use PrestaShop's **Cron tasks manager** module, which finds the module's task by itself.

Without a cron, visits to the shop run it at most every five minutes.

### 5. Test, then go live

**Mode** is **Sandbox (test payments)** after installation. Place an order with a [test card](https://docs.pay.com/get-started/test-your-integration/test-cards) and check that the order
becomes **Payment accepted**. To take real payments, set **Mode** to **Live**. That needs a live key and HTTPS.

## Settings

All settings are under **Payment** → **Pay.com**. In multistore, choose **All shops** in the shop selector to set the
defaults, or one shop to give it settings and a Pay.com account of its own.

| Setting | Default | What it does |
|---|---|---|
| API keys and webhook secrets | | The API key and webhook signing secret of each environment. An empty field keeps what is saved. |
| Mode | Sandbox (test payments) | Takes test payments with the sandbox key, or real payments with the live key. |
| Capture | Capture the payment when the order is placed | **Authorize only** reserves the amount at checkout. See [Authorize and capture](#authorize-and-capture). |
| Capture an authorized order when it is marked shipped | Off | With **Authorize only**. |
| Payment form | Card fields in the checkout's own style, with your payment methods listed | The other choice is **Pay.com's form (cards, wallets and local methods)**, with every method in it. |
| Payment methods at checkout | Each payment method is its own option | With card fields. The other choice lists all methods inside one option. |
| Options at checkout | All on | With each method as its own option. Turn off a method to hide it from the checkout. The card can't be turned off. |
| Offer Apple Pay and Google Pay as payment methods | On | With card fields. Lists the wallets among the payment methods. |
| Signed-in customers can save cards | On | Customers save cards in their account and pay with them later. |
| Apple Pay and Google Pay on product pages, on the cart page, in the added-to-cart window, and at the top of the checkout page | On | [Express checkout](#express-checkout) buttons, one setting for each place. |
| Card option title | `Credit or debit card` | Name of the card option when each payment method is its own option. |
| Payment option title | `Pay by card or wallet` | Name of the option when the methods are listed in one option, or with Pay.com's form. |
| Reference prefix | Empty | Put before the order reference in the Pay.com dashboard. Use a different prefix for each shop on the same Pay.com account. Up to 16 letters, digits, hyphens and underscores. |
| Debug log | Off | Writes what the module does to `var/logs/pay_com_payments-*.log`. Keys, secrets and card data are never logged. |

The page also has:

- **Your payment methods**: the methods your Pay.com account offers. They are read when you save a key and once a day.
  **Refresh** reads them now.
- **Apple Pay domain**: whether your domain is registered for Apple Pay, and the button that registers it.
- **Cron**: when it last ran, its URL and its token.
- **Disconnect**: removes an environment's key from the shop. Delete the key in the Pay.com dashboard too.

API keys and webhook secrets are encrypted with the shop's `_NEW_COOKIE_KEY_`. If you copy the database to a shop with
another key, enter them again there. When you replace a webhook secret, the old one works for 24 more hours, so events
already on their way are still accepted.

### Currencies and countries

PrestaShop's own payment restrictions apply: under **Payment** → **Preferences**, choose the currencies, countries,
customer groups and carriers the module is offered for.

## Checkout

With the default settings, the payment step shows the card, Apple Pay, Google Pay and one option for each other method
of your Pay.com account. An option appears only when Pay.com offers it for the order's amount, currency and country,
and a wallet only when the customer's browser supports it. Methods without an option of their own are under **Other
payment methods**.

- Methods that need more details, such as a bank or a BLIK code, show those inputs at checkout.
- Methods that finish on the provider's site take the customer there and back.
- For Apple Pay and Google Pay, the wallet's button replaces **Place order** and pays with the details entered at
  checkout.
- The order shows which method paid, for example **Pay.com (PayPal)**.
- Change the names of generic options, such as **Other payment methods**, under **International** → **Translations**.

If card fields can't be used for an order, the checkout shows Pay.com's form instead.

### Express checkout

Apple Pay and Google Pay buttons let customers pay without the checkout's steps. The wallet provides the email, phone
and addresses. PrestaShop calculates shipping and tax for the address and validates the order as usual.

- On a product page, the button buys only that product. The customer's cart stays as it was.
- On the cart page, in the added-to-cart window and at the top of the checkout, it buys the whole cart.

The buttons are hidden in catalog mode, for products that can't be ordered or need customization, for guests when guest
checkout is off, and when you made a field required that a wallet doesn't provide: company, VAT number, identification
number or birthday. If customers must accept your terms of service, a checkbox appears next to the buttons.

### Apple Pay domain

Apple Pay works only on domains registered with Apple. Under **Apple Pay domain**, click **Register domain** in each
environment you use. The module serves the file Apple checks at
`/.well-known/apple-developer-merchantid-domain-association`. The shop must be on HTTPS at the root of its domain. The
page warns you when a file on the server, or another module, answers at that address first.

## Saved cards

Signed-in customers can save a card under **My account** → **Saved cards**, or while paying with Pay.com's form, and
pay with it later. Card fields don't save cards at checkout.

Pay.com stores the card. Your shop stores its brand, last four digits, expiry date and an ID that works only with your
Pay.com account. Deleting a card in **My account** also deletes it at Pay.com.

## Orders

### Order status

| Payment | Order status |
|---|---|
| Order placed, not paid yet | **Awaiting Pay.com payment** |
| Paid | **Payment accepted**, or **On backorder (paid)** |
| Authorized, not captured | **Pay.com payment authorized** |
| Waiting for funds, such as a bank debit | **Awaiting Pay.com funds**. Don't ship yet. |
| Failed | **Payment error**. Items go back in stock, and the customer gets a copy of the cart to try again. |
| Needs your review | **Pay.com payment to review**, with the reason in a message on the order |

PrestaShop's order confirmation email is sent once the payment is made or authorized.

Your shop learns the result when the customer returns, from the webhook, and from a check every 15 minutes. An order
is settled even when the customer closes the browser after paying. An order still unpaid after 24 hours is cancelled.

Once you move an order to another status, such as **Processing in progress** or **Shipped**, the module leaves it there
and records later payment changes as messages on the order.

A payment that completes after its order went to **Payment error** reopens the order, unless the customer has ordered
that cart again. A payment for a cancelled order is refunded.

### The Pay.com block

The order page has a **Pay.com** block with the payment, its state and these actions:

| Action | What it does |
|---|---|
| Capture | Captures an authorized payment. |
| Release authorization | Gives the reserved amount back to the customer. |
| Accept payment, Deny payment | Decide a payment that needs review. |
| Check with Pay.com | Reads the payment's current state now. |

### Authorize and capture

With **Capture** set to **Authorize only**, the payment is reserved and the order is **Pay.com payment authorized**.

- Capture it with **Capture** on the order, or by marking the order shipped when **Capture an authorized order when it
  is marked shipped** is on.
- If a capture on shipping fails, PrestaShop 9 stops the status change and shows the reason. PrestaShop 8 can't stop it:
  the order goes to **Pay.com payment to review** instead.
- Cancelling the order releases the authorization.
- Capture within seven days. After that the authorization expires and the order is cancelled.

### Refunds

Refund an order with PrestaShop's own tools: a partial refund, a standard refund or a return. The credit slip's amount
is refunded at Pay.com. If you choose **Generate a voucher**, no money is refunded.

A refund made in the Pay.com dashboard is noted on the order. If you then create a credit slip for the same amount, it
isn't refunded twice. If a bank rejects a refund, the order's **Pay.com** block says so.

### Orders to review

An order goes to **Pay.com payment to review** when the amount or currency paid doesn't match the order, or when the
payment is disputed. Check the payment in the Pay.com dashboard. **Accept payment** keeps it and moves the order on.
**Deny payment**, or cancelling the order, returns the money.

## Not supported

- Subscriptions. PrestaShop has none of its own.
- Storefronts that don't use PrestaShop's checkout.

## Data and external services

| Host | Used for |
|---|---|
| `js.pay.com`, and `js.staging.pay.com` in sandbox mode | The checkout loads Pay.com's JavaScript and payment frames. Your server downloads Apple's domain file from here at most once a day. |
| `api.pay.com`, and `api.sandbox.pay.com` in sandbox mode | Your server creates, confirms, captures and refunds payments, manages saved cards and registers your Apple Pay domain. |

Your server sends Pay.com the order's amount, currency and reference, the billing and shipping details, and a random ID
for the customer.

If your site has a Content Security Policy, allow these hosts. The wallets and Click to Pay load their own scripts.

| Directive | Hosts |
|---|---|
| `script-src` | `*.pay.com`, `pay.google.com`, `applepay.cdn-apple.com`, `www.paypal.com`, `www.sandbox.paypal.com`, `www.paypalobjects.com`, `secure.checkout.visa.com`, `sandbox.secure.checkout.visa.com` |
| `frame-src` | `*.pay.com`, `pay.google.com`, `www.paypal.com`, `www.sandbox.paypal.com`, `secure.checkout.visa.com`, `sandbox.secure.checkout.visa.com`, `src.mastercard.com`, `sandbox.src.mastercard.com`, `vts.auth.visa.com`, `sbx.vts.auth.visa.com`, `embed.lottiefiles.com` |
| `connect-src` | `*.pay.com`, `pay.google.com`, `google.com`, `www.paypal.com`, `www.sandbox.paypal.com`, `secure.checkout.visa.com`, `sandbox.secure.checkout.visa.com`, `src.mastercard.com`, `sandbox.src.mastercard.com` |
| `img-src` | `*.pay.com`, `www.gstatic.com`, `www.paypalobjects.com`, `t.paypal.com`, `assets.mastercard.com`, `*.assets.mastercard.com` |
| `form-action` | `*.pay.com` |

See Pay.com's [privacy policy](https://pay.com/legal/privacy-policy).

## Troubleshooting

| Problem | What to check |
|---|---|
| Pay.com doesn't show at checkout | The environment that **Mode** selects has a key: the top of the module's page says which one is missing. The cart's currency, country, group and carrier are allowed under **Payment** → **Preferences**. |
| A key isn't accepted | The key matches the environment and is for one workspace. For a live key, your server's IP address is allowed. |
| A payment method is missing | It is turned on in the Pay.com dashboard and under **Options at checkout**, and available for the order's currency, country and amount. Click **Refresh** under **Your payment methods**. |
| Apple Pay doesn't show | The domain is registered in the current environment, the page is on HTTPS, and the browser supports Apple Pay. |
| Orders are paid only after some minutes | The webhook's URL, events and signing secret. A firewall or maintenance mode must not block the webhook URL. |
| Orders stay **Awaiting Pay.com payment** after a payment | The cron runs: see **Last run** under **Cron**. |
| "Too many payment attempts" | A customer started more than 20 payment sessions in 15 minutes. |

Turn on **Debug log** and look in `var/logs/` for details.

## Uninstall

Uninstalling the module, or **Reset**, removes its settings, keys and secrets. Orders keep their payment details, and
customers keep their saved cards, so both work again if you reinstall it. Delete the API key and the webhook endpoint
in the Pay.com dashboard as well.

## Support

- [Documentation](https://docs.pay.com/payments/plugins/prestashop)
- Contact Pay.com support from your [dashboard](https://dashboard.pay.com). Don't post API keys or customer data in
  GitHub issues.

## License

[MIT](LICENSE)
