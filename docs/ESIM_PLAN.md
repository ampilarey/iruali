# Travel eSIMs on iruali: plan

Status (2026-12-01): the owner agreed to the plan and every recommendation in it. **Steps 0, 1 and 2 are built:** iruali's own shop, the connection with the plan list and pricing (Admin →
Travel eSIMs; the owner's real account connected and its plans loaded on 2026-12-01), and the shop itself:
`/esim`, a destination's plans, checkout through BML as a guest or signed in, the eSIM bought from eSIM
Access when the order is paid, and the QR code on the order page. The owner's first real purchase
(Saudi Arabia 1 GB, 2026-12-01) was issued within a minute. **Step 3 is built too**, except daily plans. Selling is still off until the owner ticks "Sell eSIMs to customers".

Step 3, as built:
- **My Account → My eSIMs** and the order page: not installed / installed / in use / used up / ended, data
  left, when it ends. Read from eSIM Access when the figures are 15 minutes old (its own usage figures
  are a few hours behind).
- **Reminders** (email, Telegram), once each: 100 MB or less left, and a day left, with a top-up link.
- **Top-ups:** the plans eSIM Access offers for that eSIM, priced with the same rate and margin, paid
  through BML, added to the same eSIM. Not refundable once added.
- **Cancel an unused eSIM:** by the customer (order page) or the team (Admin → Travel eSIMs). eSIM
  Access is asked first; only one never installed and never used is cancelled. Its cost returns to the
  balance, the order is cancelled and the refund is raised (sent from BML's portal as usual).
- **Notifications from eSIM Access** (Admin → Travel eSIMs → switch on): its calls carry no signature,
  so the address holds a random key and each call only makes iruali ask eSIM Access itself.
- **Balance:** a plan the balance cannot pay for is not sold; a team alert when it is under the amount
  set in Admin (USD 10 unless changed), at most twice a day.
- **Admin → Travel eSIMs:** the eSIMs sold with status, price and cost, this month's sales, cost and
  profit, "Check" and "Cancel and refund".

**Day-pass plans** (a fresh amount each day, for the days the customer picks from a list up to 365) are built
behind their own switch, "Sell day-pass plans too" in Admin → Travel eSIMs, off at first. While it is off
only admins see them on a destination's page, marked as a test, and can buy one. How eSIM Access charges for
them could not be confirmed from its documentation, so iruali offers it one day's price times the days
(`periodNum` and the amount on `esim/order`); eSIM Access checks that amount, and an order it refuses is
failed and refunded, never bought at another price. The owner buys one as a test before switching it on.
Also not built: the wallet and points on eSIMs; eSIMs with a phone number; a second wholesaler.

Added after step 3 (2026-12-02), from the owner's use of the live site and a comparison with dhas.mv:
- **Finding it:** Travel eSIMs is in the admin menu, the dashboard shortcuts and at the top of Admin →
  Settings; while selling is on, `/esim` is in the shop's top bar, phone menu and footer.
- **`/esim`:** a hero, popular destinations and regional plans as cards, every country with its flag (an
  emoji from the code), a count and search, "How it works" and a list of phones that usually support eSIM.
- **A destination's page:** a picker (network where there is a choice, data, how long) with a "Your plan"
  box; each choice ticks the plan's own radio button, so the form works without JavaScript.
- **Sale:** `esim_sale_percent` (Admin → Travel eSIMs): the usual price crossed out, a "% off" badge with
  what the sale really takes off that plan after rounding, never under the cost. Not on top-ups.
- **Promo codes:** a voucher marked "For travel eSIMs" (`vouchers.for_esim`) works on the eSIM page and
  nowhere else; ordinary and automatic vouchers do not work on eSIMs.
- **Coverage note** per destination (`esim_locations.note`), written in Admin, kept through a refresh.
- **Guest purchases:** a guest's eSIM joins the account that has proven the mobile number or email typed
  at checkout (on sign-in and on My eSIMs), and fills that account's empty name and email (the email
  unproven). Ordinary guest orders are still matched by proven email only.
- **An account for a buyer who was not signed in** (`App\Services\Esim\EsimAccount`, `users.provisional_at`):
  made when the eSIM is paid for, with the name, mobile and email typed, none of them proven, no password,
  nobody signed in. Not made when the email or the mobile already has an account (the eSIM joins that one at
  sign-in). Its owner signs in with a code to the email (typing the mobile sends the code to the email too,
  since the number is unproven). A mistyped email: "Not you?" at sign-in makes an account from the SMS code,
  and the eSIM moves to it. Every eSIM order also has a private link (email and SMS) that needs no sign-in.
  **Cleared when never used** (`accounts:purge-provisional`, daily): 180 days after it was made, once every
  eSIM on it is over and it has no other order, refund due, wallet or points, its orders become guest orders
  again (the private link still opens them) and the account is erased the usual way
  (`CustomerAccountService::erase()`). `--dry-run` lists what would go.
- The hidden products behind eSIM and gift-card orders (`Product::SYSTEM_SLUGS`) are not listed or approved.

**One wholesaler only.** The catalogue, ordering, top-ups, cancelling and the balance call eSIM Access
directly, and plans and eSIMs sold carry no wholesaler mark. A second one needs a common layer, a mark on
both tables, its own client and its own keys, balance and margin in Admin: about the size of step 1. To be
shaped around a second real API once the owner has an account with one.

Earlier note: selling was off until the owner had made a test purchase (an admin can open `/esim` and buy while it is off).

Built differently from this plan in step 2:
- **Fixed-data plans** are sold, and day-pass plans once their switch is on (above).
- **Bank transfer while the card gateway is off.** `EsimOrderService::payWith()`: by card when BML is on
  (the eSIM arrives within a minute); otherwise, when bank transfer is on (Admin → Settings → Payment
  methods), the order page shows iruali's account and takes the slip, and the eSIM is bought from eSIM
  Access and emailed only when an admin presses "Confirm payment received" on the order. No slip within
  the hours set there: the order is cancelled and nothing is bought. The same for top-ups.
- **Card (BML) only (as first built).** The wallet, loyalty points to spend and vouchers are not offered on eSIMs yet.
- **"Refunded automatically"** means: the order is cancelled, the refund is raised for the team and
  everyone is told at once. The card refund itself is sent by the team in BML's portal, as for every
  cancelled paid order (BML has no refund API here).
- The QR code is drawn on iruali's own page from the activation code; nothing is loaded from eSIM
  Access's image site. The codes are not put in the email: it links to the order page.

The owner has a reseller account at **eSIM Access** and wants to sell travel eSIMs to Maldivians going
abroad, starting with Saudi Arabia, India, Malaysia and Sri Lanka. The margin is set in Admin later.
The model looked at is dhas.mv's eSIM section (its own page; pick a country, a network, total or daily
data, an amount; pay through BML; the QR by email; "My eSIMs" and "Top up").

## Where it lives

- **Its own section on the main website:** `iruali.mv/esim`, with a link in the menu. Not ordinary
  products in a shop: an eSIM has no stock, no delivery and no packing, and the plans (200+
  countries, prices that change) come live from eSIM Access.
- **Sold by iruali's own shop.** Every eSIM sale is an ordinary iruali order whose seller is iruali's
  shop, so receipts, GST invoices, finance reports, refunds, vouchers, the wallet and loyalty points
  all work as they do for any order.

### iruali's own shop (step 0)

Today "Iruali" is an ordinary shop that happens to belong to the admin account: the website does
not know it is iruali's own. That causes small problems now and a real one for eSIMs (which shop
sells them?):

- The company's details are typed twice: Admin → Settings (shown on policies and receipts) and the
  shop's own profile, bank and GST pages.
- The shop is treated like a vendor for earnings and payouts, although it is iruali's own money (to
  be checked in the code when this step is built: how its commission and payouts behave today).
- Nothing tells customers that this shop is iruali itself.

Plan: **Admin → Settings → "iruali's own shop"**: choose which shop is iruali's (one setting). For
that shop:

- commission is 0 and it is left out of payouts and payout batches (its sales are iruali's income,
  reported as such in Finance);
- its invoices use the company details and GST number from Admin → Settings, so they are entered once;
- its page and its products say "Sold by iruali" with an official mark;
- eSIM orders belong to it (gift cards already hang on the first admin account, which is the same idea
  done informally; they move to this setting too).

Everything else stays as for any shop (product approval, Seller Centre, orders, returns), so iruali
plays by its own marketplace rules. If no shop is chosen, eSIMs cannot be switched on.

## What the customer sees

1. **`/esim`**: the owner's featured destinations first (Saudi Arabia, India, Malaysia, Sri Lanka;
   chosen in Admin), then regional and global plans, then every country with a search box.
2. **A destination page** (`/esim/in`): the plans for that country as simple choices: total data
   or a daily amount, how much, how many days; a network choice only where eSIM Access offers
   more than one. The price in MVR, GST included. Before paying: "Does my phone work?" (dial
   `*#06#`, look for an EID; the phone must be unlocked), what the plan covers, data only or with
   SMS, and when to install it.
3. **Pay**: a short checkout with no delivery step (name, email, mobile; signed-in customers have
   these already). Card through BML, or the wallet. A tick box: "an installed eSIM cannot be
   refunded".
4. **Straight after payment**: the QR code, the manual codes and the install steps on the order
   page, by email, and a link by SMS or Telegram for those who use them.
5. **My Account → My eSIMs**: each eSIM with its status, data left and days left (refreshed from
   eSIM Access), the QR again, and **Top up**. Signed-in only: on dhas.mv anyone who knows an email
   address can look up that person's eSIMs. A guest uses the private link in their email.
6. **Reminders**: when 100 MB or one day is left, a message with a top-up link.

Dhivehi and phone layout as everywhere on the site.

## What the owner sees (Admin → eSIM)

- **Connection**: the eSIM Access access code and secret key, pasted here, kept encrypted and never
  shown again (as with the Telegram token). A "Test connection" button shows the balance.
- **Balance** in US dollars, with a team alert when it is low (eSIM Access also sends one at 25% and
  10%), and selling stops by itself for a plan the balance cannot cover.
- **Pricing**: the USD exchange rate, the margin (one percentage, with an optional different one per
  country), and rounding (for example up to the next MVR). Shows wholesale cost, selling price and
  profit for each plan.
- **Destinations**: which are featured and in what order; switch a country or a single plan off.
- **Orders and eSIMs**: every eSIM sold with its status and usage; cancel an unused one (the cost
  goes back to the eSIM Access balance and the customer is refunded); see failures.
- **Reports**: sales, cost and profit by day and by country.

## How eSIM Access works (from its API reference, read 2026-12-01)

- `https://api.esimaccess.com`, every call a POST with the access code in a header, signed with the
  secret key (HMAC-SHA256). 8 requests a second at most.
- **There is no test environment.** Testing is done live: buy an eSIM and cancel it unused (the
  cost returns to the balance), or ask eSIM Access for test funds.
- **Prices** are in 1/10,000 of a US dollar (10000 = USD 1.00); data in bytes; times in UTC.
- **Plans** (`package/list`): by country, region (`!RG`) or global (`!GL`); fixed-data plans and
  "day pass" plans (a daily amount for 1 to 365 days, cheaper per day for longer trips). Each has a
  code, name, price, data, days, countries and networks covered, speed, whether it takes SMS, whether
  it can be topped up, and whether its days start at install or at first connection.
- **Ordering** (`esim/order`): a unique reference from iruali (sent again, it is the same order, so
  a retry never buys twice), the plan code and the expected price (refused if the price changed).
  The eSIM is prepared in the background, usually within 30 seconds; a notification says when it is
  ready, then `esim/query` gives the QR code, activation code and ICCID.
- **Top up** (`esim/topup`), **cancel** an unused eSIM for a refund to the balance (`esim/cancel`),
  suspend, revoke, **usage** (updated every 2 to 3 hours, not live), **balance**.
- **Notifications to iruali** (a webhook): eSIM ready, status changes (in use, used up, expired,
  cancelled), data thresholds, one day of validity left, balance low. They carry no signature, only
  a list of sender IP addresses, so iruali treats one as a hint and always asks the API for the
  truth before acting (as it does with BML).
- Errors that matter: 200007 not enough balance, 200005/200006 the price changed, 200011 no profiles
  left for the plan, 200010 not ready yet.

## Money and failure cases

- **Price shown = price charged.** The plan list is cached (refreshed every few hours and on
  demand); the selling price is worked out from the wholesale price, the exchange rate and the
  margin. At payment the wholesale price is checked again: if it rose past the margin, the order is
  not placed and the customer is refunded and told.
- **Paid but no eSIM** (balance empty, plan gone, eSIM Access down): tried again for a short while,
  then refunded automatically to the card or wallet, the customer is told, and the team gets an alert.
  Nobody pays and waits in silence.
- **Never bought twice.** One reference per order line, so a retry or a double webhook cannot order
  a second eSIM.
- **Refunds:** an unused eSIM can be cancelled and refunded (by the customer from My eSIMs, or by
  the team). An installed one cannot. The refund policy and the checkout tick box say so.
- **Wholesale cost** of each eSIM is stored on the order line, so profit is exact whatever the
  exchange rate does later.
- **GST** as for any sale by iruali's shop.

## Building it, in steps

1. **Step 0: iruali's own shop** (the setting and what follows from it, above).
2. **Step 1: connection and catalogue.** The eSIM Access client (signed calls, errors, rate
   limit), the keys in Admin, the balance, the plan list cached in the database, pricing settings,
   Admin → eSIM. Nothing is sold yet.
3. **Step 2: the shop.** `/esim`, destination pages, the plan picker, checkout through BML, ordering
   after payment, the QR on the order page and by email, automatic refund on failure. One real test
   purchase (cancelled unused).
4. **Step 3: after the sale.** My eSIMs with usage, top-ups, the webhook, low-data and expiry
   reminders, cancel-and-refund, low-balance alerts, reports.
5. **Later:** a second wholesaler for more network choices or plans with calls (not prepared for in
   the code: see "One wholesaler only" above), eSIMs with a phone number, an install link that opens the
   phone's eSIM settings directly.

Each step is a pull request with tests, checked at phone width.

## Before selling (owner)

- [ ] Tell BML that iruali will sell travel eSIMs (a digital product delivered at once), and update the
      refund policy (this plan adds the wording).
- [ ] Put money in the eSIM Access balance (by card, PayPal or wire transfer, in US dollars).
- [ ] In the eSIM Access console, under Developer, copy the access code and secret key into Admin → eSIM
      (step 1). Never into a chat or a command.
- [ ] Choose the margin and the exchange rate in Admin → eSIM.

## Decisions (owner)

- [x] Add the "iruali's own shop" setting (step 0, built), or keep the Iruali shop as an ordinary shop and only
      point eSIMs at it.
- [x] Guests can buy an eSIM without an account (recommended: yes, as dhas.mv does).
- [x] Customers can cancel an unused eSIM themselves for a refund (recommended: yes), or only the team.
- [x] Loyalty points and vouchers apply to eSIMs (recommended: points yes; vouchers only those marked
      for eSIMs, since margins are thin).
