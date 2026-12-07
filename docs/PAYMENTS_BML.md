# Card payments with BML Connect

iruali takes card payments (Visa, Mastercard, American Express, Maestro, UnionPay) through **BML Connect**, the Bank of Maldives
payment gateway, using its redirect method: the customer places the order, pays on BML's secure page, and comes
back to their order page. iruali never sees card details.

## Setup

Putting the key on the server: never paste it into a command or chat. In cPanel → Terminal, in the app folder
(`/home/iruali/test` for test.iruali.mv, `/home/iruali/iruali` for iruali.mv), define the `setenv` helper from
`SERVERS.md`, then:

```bash
bmlkey() { read -s -p "BML API key: " k; echo; setenv BML_API_KEY "$k"; unset k; php artisan config:cache; php artisan iruali:ready; }
```

and type `bmlkey` on its own line (set `BML_ENVIRONMENT` with `setenv BML_ENVIRONMENT sandbox` or `production`).

1. Get a BML Connect merchant account from Bank of Maldives and sign in to the merchant portal.
2. In the portal, create an app and copy its **API key**. Start in the **UAT (sandbox)** environment.
3. On the server, add to `.env`:

   ```
   BML_API_KEY=your_api_key
   BML_ENVIRONMENT=sandbox        # production when BML approves the go-live
   ```

   then run `php artisan config:clear` (the deploy scripts cache config for you).

   Optional, matching the Bake & Grill and Akuru setups:

   | Variable | Use |
   | --- | --- |
   | `BML_CURRENCY` | Sandbox only: `USD` (default, BML's UAT only takes USD) or `MVR`. Live payments are always MVR |
   | `BML_AUTH_MODE` | `auto` (default: the key as it is, on the sandbox/UAT and live; live BML refuses a JWT key sent with `Bearer`), `raw`, `bearer_jwt`, `bearer_basic` (needs `BML_APP_ID`) |
   | `BML_APP_ID` | App ID from the portal, for `bearer_basic` |
   | `BML_WEBHOOK_SECRET` | Optional. Webhook secret from the portal, if it shows one; enables `X-BML-Signature` HMAC checking. Without it webhooks are checked with the API key (`X-Signature`) |
   | `BML_EXTERNAL_TERMS_URL` | Terms URL sent to BML (defaults to `/terms`) |

   In the BML portal, set the **webhook URL** to `https://<your-site>/api/payments/bml/webhook`. The webhook
   host must match the site the Connect app is registered for, or BML rejects new transactions.
4. Admin → Settings → **Payments** shows whether card payments are on, and whether it is the sandbox.
   Until `BML_API_KEY` is set, card payment is not offered; bank transfer and cash on delivery can be switched on
   meanwhile in Admin → Settings → Payment methods (see the last section).
5. Make sure the Laravel scheduler runs (cPanel → Cron Jobs):

   ```
   * * * * * cd /path/to/iruali && php artisan schedule:run >> /dev/null 2>&1
   ```

   It cancels card orders that are still unpaid after 24 hours so their stock goes back on sale
   (`php artisan orders:cancel-unpaid-card`).

### Testing on BML's UAT

A 401 "Unauthorized" (`PP-C-004`) when a payment starts means BML refused the key: UAT wants the plain key
(`BML_AUTH_MODE=raw`, what `auto` now sends on the sandbox), and it must be the app's **API key**, not its public key.


BML's UAT only accepts **USD**. With `BML_ENVIRONMENT=sandbox`, iruali sends each card payment to BML as the same
figure in USD (an MVR 275.00 order is sent as USD 275.00; it is test money, nothing is charged). The payment record
stores USD and the return check expects USD back, so test orders still turn "paid". Admin → Settings → Payments says
which currency the sandbox uses. With `BML_ENVIRONMENT=production` the currency is always MVR, whatever
`BML_CURRENCY` says, so nothing has to be undone at go-live.

Steps on test.iruali.mv (`/home/iruali/test`): set the UAT key with `bmlkey`, `setenv BML_ENVIRONMENT sandbox`,
`php artisan config:cache`, set the UAT app's webhook to `https://test.iruali.mv/api/payments/bml/webhook`, check that
"Card payment (BML)" is ticked in Admin → Settings → Payment methods (it is by default), then pay a test order with BML's UAT test card.

When BML approves you for live payments, swap in the production API key, set `BML_ENVIRONMENT=production`, and
place one small real order to check the whole path.

## How it works

| Step | What happens |
| --- | --- |
| Checkout | Order is created (stock is reserved) with payment method `bml`, then the customer is sent to BML. |
| BML page | Customer pays. BML sends them back to `/payments/bml/return/{order}/{token?}` (the token only on guest orders). |
| Return | iruali **asks BML's API** for the transaction (`GET /v2/transactions/{id}`). Only `CONFIRMED` with a matching amount, currency and reference marks the order paid. |
| Webhook | BML also calls `POST /api/payments/bml/webhook` (sent with each transaction). The signature (`X-Signature` = SHA-256 of nonce + timestamp + API key) is checked, then the API is asked again. |
| Not paid | The order page shows **Pay now** to try again. Each try is a new BML transaction; `localId` is the order number in letters and digits only plus `P1`, `P2`, … (BML rejects other characters). |
| Admin | The order page lists every attempt and its BML state, with **Check with BML** to refresh. |
| Safety net | Every 5 minutes `payments:reconcile-bml` asks BML about card payments still open from the last 3 days (at least 3 minutes old), so a payment is recorded even if both the return and the webhook were lost. Money that arrives for an order already cancelled is flagged as a refund due, which emails the contact address and sends a team alert. |

Amounts are sent in laari (MVR 1.00 = 100). Each transaction also sends `paymentPortalExperience`
(`externalWebsiteTermsAccepted: true` and the terms URL), which BML Connect v2 expects. Each attempt is
stored in the `payment_transactions` table.

The website requirements BML checks before go-live are covered in [BML_COMPLIANCE.md](BML_COMPLIANCE.md).

## Refunds

Refund card payments in the BML merchant portal. If a paid card order is cancelled, the admin order page
reminds you to refund it.

## API reference

- Sandbox: `https://api.uat.merchants.bankofmaldives.com.mv/public`
- Production: `https://api.merchants.bankofmaldives.com.mv/public`
- Header: `Authorization: <API key>`
- BML docs: https://docs.merchants.bankofmaldives.com.mv

## Bank transfer and cash on delivery (fallbacks)

For when card payment is not available (BML not set up yet, or the gateway has a problem), admins
switch payment methods in **Admin → Settings → Payment methods** (`ManualPaymentService`):

- **Card payment (BML)** can be unticked for a while; it is offered only when BML is set up too.
- **Bank transfer** needs the account (bank, name, number; optional note). The customer sees the
  account, the amount and the order number as the reference on the order page, and uploads the
  transfer slip there (photo or PDF, kept on the private disk; signed link for guests). The contact
  email is told; Admin → Inbox shows "Bank transfers to check". On the order page an admin (or finance
  staff) views the slip and presses **Confirm payment received** (optional bank reference): the order
  is then paid like a card order (`PaymentService::confirm()`: invoices, points, customer email) and the
  shops are emailed to send it (`ShopOrderPaid`). No slip within the hours set (default 24) cancels
  the order and puts its stock back (`orders:cancel-unpaid-transfer`, hourly).
- **Cash on delivery** is for orders from one shop, with no pre-order lines, optionally up to an
  amount and only to Greater Malé. The shop is told to collect the cash (new-order email and its order
  page); pickup orders can be made ready before payment. An admin presses **Cash received** once the
  money is with iruali.

Until a payment is confirmed the order is unpaid, so the shops' earnings on it are not payable. A
paid transfer or cash order that is cancelled is flagged for a refund, sent back by bank transfer (or
to the wallet). The policies (terms, delivery, refunds) describe whichever methods are switched on.
