# Build plan: Business tools

For whoever builds this (written to be handed to another model). What it is and why is in
`docs/BUSINESS_TOOLS_PLAN.md`: read it first, then `AGENTS.md`, `docs/SERVERS.md` and
`docs/BUILD_PLAN_2026_12.md` → "Rules for every task". This file is the work, in fourteen parts
(0 to 13). A reviewer checks every part against its "Done when" list **before** it is merged.

The owner uses a phone, is not technical, and must never be asked for a key or password in chat.

## Rules for every part

- **One pull request per part, in order, from `claude/repo-overview-ikzogd` to `main`. Never push
  to `main`. The builder does not merge.** When a part's three CI checks have run and passed on its
  head commit, the builder stops and reports: what was built, what was checked and how, what was
  not checked, and anything in this plan it had to change and why. The reviewer reads the diff,
  runs the part, and merges or sends it back. Do not start the next part on top of an unmerged one.
- A part that grows past about 1,500 changed lines (tests aside) is split into `Na`, `Nb` pull
  requests, each safe to deploy by itself. Say so in the report.
- All of "Rules for every task" in `docs/BUILD_PLAN_2026_12.md` apply: MariaDB for tests, Pint,
  Larastan level 5 with no ignores, `<script @nonce>`, named throttles, `config()` or
  `Setting::get()`, Dhivehi in `resources/lang/dv.json` for every seller- and customer-facing
  `__()` string (admin pages are English only), `npm run build` and commit `public/build/` after
  class changes, personal-looking columns in `AnonymiseCommand::COVERED` or
  `AnonymiseTest::NOT_PERSONAL`, every page opened at 390×844 with `scrollWidth` 390 and the
  screenshot looked at, buttons 44 px tall.
- **Off until switched on.** A shop with no feature switched on sees one new Seller Centre link
  ("Business tools", the page that describes the features) and nothing else changes for it. Every
  part must be safe to deploy by itself.
- **The marketplace never depends on Business tools.** Nothing in cart, checkout, payment, order
  or payout code may call into `App\Business` directly. The links run from events, after the
  marketplace's own transaction has committed, inside a `try` that reports and carries on.
- **No guessing at the marketplace's behaviour.** Before hooking into orders, stock, payouts,
  invoices or GST, read the code and the matching section of `docs/FEATURES.md`, and name the
  classes you hooked in the pull request.
- If this plan is wrong or unclear on a point, do the safer thing, say so in the report, and do
  not widen the part.

## How it is laid out

| What | Where |
|---|---|
| Code | `app/Business/` (namespace `App\Business`): `Models/`, `Services/`, `Http/Controllers/`, `Support/`, `Telegram/` |
| Seller routes | `routes/web/business.php`, names `seller.business.*`, under the existing `role:seller` middleware plus `business:{feature}` |
| Admin routes | `routes/web/business-admin.php`, names `admin.business.*`, added to `config/staff.php` |
| Views | `resources/views/seller/business/`, `resources/views/admin/business/` |
| Settings | `config/business.php` (the feature list, default prices, grace days, units, words per kind of business) |
| Tables | All start with `biz_`, except `shop_features` and `shop_feature_charges` |
| Tests | `tests/Feature/Business/` |

**The shop.** A shop is its owner's `users` row, as everywhere in iruali (`seller_id`,
`CurrentShop::get()`). Every `biz_` table has `shop_id` (the owner's user id, indexed, first in
every composite index).

**One scope for every model.** `App\Business\Support\OfShop` is a trait on every model in
`app/Business/Models`. It adds a global scope `shop_id = BusinessContext::shopId()` and fills
`shop_id` on create. `BusinessContext` is set by the `business` middleware from `CurrentShop`, and
by hand around jobs, console commands and Telegram handlers with
`BusinessContext::for(User $shop, Closure $work)`. **With no shop set the scope matches nothing and
a create throws.** There is no "all shops" switch for seller code; admin reports use their own
query classes that name the shop.

Models extend `App\Business\Models\BusinessModel` (which uses the trait). The write rules sit in the
insert and in the "which row" part of every save and delete, so `saveQuietly()` and
`withoutEvents()` cannot skip them. Writing round the models can: Business tools code does not use
`withoutGlobalScope`, query-builder `insert()` / `upsert()`, or `DB::table()` / `DB::statement()`
(`ShopIsolationTest` fails on them; one that is truly needed goes on that test's `ALLOWED` list
with the reason). The `business` middleware clears `BusinessContext` when the response has been
sent, so a test making several requests never carries one shop into the next.

**Numbers.** Money columns are `decimal(14,2)` MVR, quantities `decimal(14,3)`, unit costs
`decimal(14,4)`. In PHP, sums are done in whole laari and whole thousandths of a unit (integers)
through `App\Business\Support\Num`; floats are never added up. Display uses `App\Support\Money`.

**Posted means fixed.** A purchase, sale, payment, expense, batch or trip settlement is a draft
until posted. Posting writes the stock moves and the book entry in one database transaction. A
posted record is never edited or deleted: it is voided, which writes the opposite stock moves and
a reversing entry, and a corrected one is made. Dates on or before the shop's "books closed
through" date cannot be posted to or voided.

**One writer for stock, one for the books.**

- `StockLedger::move()` is the only code that changes stock. It locks the item's level row,
  refuses a repeated `key`, writes a `biz_stock_moves` row (signed quantity, unit cost, value,
  balance after, kind, source, date, who) and updates `biz_stock_levels`. Cost is a moving average
  per item: a receipt changes the item's average; an issue uses the average at that moment.
- `Books::post()` is the only code that writes `biz_entries` and `biz_entry_lines`. It refuses an
  entry whose debits and credits differ. Sellers never see the words debit and credit: pages show
  "what I owe", "what I am owed", "profit".

**The accounts each shop starts with** (`biz_accounts`, made on first use, each with a fixed
`key`): cash, bank, owed by customers, stock, owed to suppliers, GST on sales, GST on purchases,
wages owed, shares owed, owner's money, sales, cost of goods sold, stock gain or loss, crew and
worker shares, and one expense account per category in `config/business.php`. A shop can add
money accounts (another bank account, a cash box) and expense categories.

**Checking itself.** `php artisan business:check {shop?}` proves, per shop: every entry balances;
the stock account equals the sum of stock move values; every level equals the sum of its moves;
what each person owes or is owed equals their documents less their payments. It runs nightly and
reports a failure through `report()`. Every feature test ends by calling the same check.

**Words by kind of business.** A shop picks its kind once (fishing, farming, shop, food making,
other). `config/business.php` maps the kind to words (Trip / Harvest / Job; Boat / Field; Catch /
Crop; Crew / Workers), starting units, example items and expense categories. Code and tables use
the neutral names (`trip`, `asset`, `output`).

---

## Part 0: ground work

1. **Backups off the server.** Read `docs/SERVERS.md` (`BACKUP_DISKS`) and
   `App\Support\ReadyChecks::checkBackup`. Nothing to build if the code already supports an
   off-server disk: write the owner's steps into `docs/SERVERS.md` (which bucket to create, which
   settings go in `.env`, typed on the server with `read -s` inside a function, never in chat) and
   make `iruali:ready` say plainly what is missing. The reviewer confirms with the owner that
   `iruali:ready` passes on live **before part 2 is merged**.
2. The folders, `config/business.php` with the feature list from the plan, the two empty route
   files, `BusinessContext`, the `OfShop` trait, the `business` middleware (404 for now), and
   `Num`.
3. `tests/Feature/Business/ShopIsolationTest`: finds every class in `app/Business/Models`, and for
   each proves that shop B cannot read, update or delete shop A's row, that a query with no shop
   set returns nothing, and that a create with no shop set throws. It fails when a model lacks the
   trait. It passes with zero models today.

**Done when:** the suite passes; a deploy changes nothing a seller or customer can see.

## Part 1: selling features

Tables:

- `shop_features`: shop, feature, state (`on`, `read_only`, `off`), billing (`one_time`,
  `monthly`), price, `trial_until`, `billing_from` (the day it started to be charged for),
  `billed_until` (the last day charged for, monthly fees being charged in advance), `held_at`
  (read-only for an unpaid fee), `asked_at`, note, who changed it. One row per shop and feature.
  **A shop is never charged for days a feature was free, off or set read-only by an admin, nor
  twice for a month:** `billing_from` moves to today whenever fees start to run for it.
- `shop_feature_charges`: shop, feature, period from and to, amount, status (`due`, `paid`,
  `waived`, `void`), due date, paid date, paid by (`payout`, `transfer`), the `SellerAdjustment`
  it was taken with, reference, who recorded it.

Build:

- `BusinessAccess::state(User $shop, string $feature)`, `::on()`, `::readable()`. `people` is
  readable when any other feature is. iruali's own shop (`App\Support\OwnShop`) has every feature
  on, free.
- The `business:{feature}` middleware: off is a 404; read-only lets `GET` through and answers any
  other method with a plain message ("This feature is read-only until its fee is paid").
- **Seller Centre → Business tools** (`seller.business.home`): each feature with what it does, its
  state for this shop, its price and next charge, and "Ask iruali to switch this on" (once a week
  per feature; it lands in the admin inbox, as the listing helper's ask does). The shop's charges
  and receipts.
- **Admin → Business tools**: shops with their features; per shop, each feature's state, price,
  billing, trial end date, note; the charges with "record a transfer", "waive", "void". Every
  change goes through `App\Support\Audit`.
- `business:bill`, daily: for a monthly feature that is on and past its trial, make the next
  period's charge when the paid period ends; a one-time feature makes one charge. A charge at
  price zero is not made. Take a due charge from the shop's payout the way existing deductions are
  taken (read `SellerAdjustment` and the payout code first; if a deduction cannot be shown to the
  shop on its payout statement and on iruali's invoice to it, stop and report). After
  `business.grace_days` (default 14) unpaid, set the feature to read-only; when paid, back to on.
  Tell the shop when a charge is made, three days before read-only, and at read-only (email, and
  Telegram where connected).
- A paid charge has a receipt from iruali, with GST when iruali is registered, built the way the
  commission invoice is (`docs/FEATURES.md` → "Commission invoices").

**Done when:** an admin can put a feature on trial at price zero until a date, the first monthly
charge appears the day after, an unpaid charge turns the feature read-only after the grace days
and paying turns it on again; tests cover each of those with the clock moved; a shop with nothing
switched on sees only the Business tools page.

## Part 2: people, and the books

Tables: `biz_settings` (one per shop: kind of business, books closed through, allow selling below
zero stock, default location), `biz_parties` (name, phone, address, ID or registration number,
notes; flags supplier, customer, worker; payment terms in days; credit limit; archived),
`biz_accounts`, `biz_entries`, `biz_entry_lines` (account, person, debit, credit).

Build:

- First open: a short set-up page (kind of business; GST follows the shop's existing setting in
  `ShopTaxProfile`, shown, not asked again).
- People: list with search, add and edit, each person's page with what they owe or are owed and a
  dated statement that can be printed and shared (signed link, as invoices are).
- `Books` (post, reverse, balances by account and by person, between dates), the starting accounts,
  money accounts and expense categories the shop can add, "close the books through" a date (owner
  only).
- `business:check` with its first two proofs.

**Done when:** a hand-posted entry in a test balances or is refused; a statement adds up; closed
dates refuse posting; the isolation test now covers real models; `people` pages work in English
and Dhivehi at 390 px.

## Part 3: stock (`stock`)

Tables: `biz_items` (name in English and Dhivehi, code, unit, kind: goods, raw material, supply;
tracks stock; average cost; reorder level; usual sale price; GST applies; archived),
`biz_locations` (a shop starts with one), `biz_stock_levels`, `biz_stock_moves`,
`biz_stock_counts` and their lines.

Build:

- Items and units (the unit list is in `config/business.php`: kg, g, litre, piece, box, bunch,
  bag, dozen, tray; the shop can add its own).
- `StockLedger`. Pages: stock list with value, an item's history, opening stock, adjust (with a
  reason), waste, a stock count (enter what is there; review the differences; post them as one
  adjustment).
- Low-stock alert to the shop (email and Telegram, once per item until it is back above the level).
- Posting to the books: opening stock against owner's money; adjustments and waste against stock
  gain or loss.
- Telegram: "Stock" answers the lowest items and finds one by name. (The existing `/stock` changes
  a listing's stock: with `stock` on, the button shows Business tools stock, and the old command
  stays for listings that are not linked. Say in the help which is which.)

**Done when:** two requests moving the same item at once both land and the level is right (a test
with the lock); a repeated `key` moves nothing; average cost is right after receipts at different
prices and an issue between them; a count's differences post once; `business:check` passes.

## Part 4: buying (`buying`)

Tables: `biz_docs` (kind `purchase` or `sale`, number in the shop's own series per kind, person,
date, due date, status draft / posted / void, subtotal, GST, total, paid so far, location, note,
source, entry), `biz_doc_lines` (item or a plain description, quantity, unit, unit price, GST
rate, line total), `biz_payments` (person, direction in or out, amount, date, money account,
method, reference, note, entry, void), `biz_payment_docs` (payment, document, amount).

Build:

- A purchase: supplier, date, lines (item, quantity, price **entered each time**), paid now from a
  money account or owed with a due date. Posting receives the stock at that cost and books stock
  against owed to suppliers (and GST on purchases when the shop is registered and the line has
  GST).
- Paying suppliers: one payment against one or several purchases, oldest first by default, part
  payments allowed; a payment larger than what is owed stays as credit with the supplier.
- Pages: purchases, "What I owe" (by supplier, with how late), a supplier's statement.
- Telegram: "What I owe" (totals by supplier, the overdue ones first).

**Done when:** a purchase paid in two parts shows the right balance after each; voiding a purchase
takes the stock back out at the cost it came in at and clears the debt; "What I owe" equals the
books' owed-to-suppliers balance; `business:check` passes with its fourth proof added.

## Part 5: selling on invoice (`selling`)

Build on `biz_docs` kind `sale`:

- An invoice: customer (or "cash sale"), lines (item, quantity, price), paid now or due later by
  the customer's terms. Posting issues the stock at average cost and books sales, cost of goods
  sold, owed by customers, and GST on sales when registered. A customer over their credit limit
  needs the owner's or a manager's yes.
- **Numbering and GST.** Read `docs/FEATURES.md` → "Invoices" and `ShopTaxProfile`. A
  GST-registered shop's tax invoices must stay one unbroken series: use the same numbering the
  shop's iruali invoices use. If that cannot be done safely, stop and report.
- The invoice page prints, and is shared by a signed link the customer opens without an account.
- Getting paid: as paying suppliers, the other way round.
- Reminders: a message to the customer (SMS through the existing SMS service and its limits, or a
  link to send by WhatsApp) for invoices past due, at most once a week per customer, only when the
  shop presses "Remind" or has switched automatic reminders on.
- Pages: invoices, "Who owes me" (by customer, with how late), a customer's statement.
- Telegram: "Who owes me".

**Done when:** the profit on an invoice is price less average cost at the time; a part-paid
invoice ages correctly; a void puts stock back at the cost it left at; a registered shop's GST
lines match its GST setting and an unregistered shop shows no GST anywhere.

## Part 6: money and reports (`money`)

Tables: `biz_expenses` (category, amount, GST, date, person, paid from a money account or owed,
receipt file on the private disk, trip, note, entry), `biz_transfers` (between money accounts).

Build:

- Expenses with a photo of the receipt (cleaned and stored as the listing helper's photos are:
  `App\Services\Ai\ListingPhotos`; served only to the shop's people).
- Money accounts: balance and history; move money between accounts; owner puts money in or takes
  it out.
- Reports, each for a period, each printable and as CSV: profit (sales, cost of goods, gross
  profit, expenses by category, net profit); what I own and owe (cash and bank, owed by customers,
  stock value, owed to suppliers, wages and shares owed); money in and out; GST (only when
  registered); "everything" export for an accountant (entries with account names).
- A Business tools dashboard: cash and bank, who owes me, what I owe, stock value, this month's
  profit, things needing attention (overdue invoices, bills due this week, low stock).
- Telegram: "Today" for the business (sales, money in, money out, what is due this week).

**Done when:** on a seeded month the profit report equals sales less cost less expenses worked out
by hand in the test; assets equal what is owed plus the owner's money; the CSV opens with the same
totals.

## Part 7: Telegram for Business tools

- The buttons panel (`TelegramMenu`) gains a Business tools row set for a shop chat, built from the
  features that are on and the person's role: Stock, What I owe, Who owes me, Today, and the entry
  buttons below.
- **Guided entry.** `telegram_flows` (chat, person, shop, flow, step, what has been entered, expiry
  30 minutes; one per chat). A flow asks one thing at a time with buttons where it can (pick the
  supplier from the recent ones or type a name; pick the item; type the quantity; type the price;
  paid now or later), shows the whole entry, and posts only on "Confirm". "Cancel" at every step.
  Typing something that does not fit asks again, once, with an example.
- Flows: **Bought** (a purchase), **Sold** (an invoice), **Paid a supplier**, **Got paid**,
  **Expense** (with an optional photo), **Count** (one item's stock).
- Each flow checks the person with `TelegramActions::shopActor()` against the same route the
  website uses, at the start and again at "Confirm". A read-only feature answers that it is
  read-only.
- What a flow posts is the same service call the website makes. No second copy of the rules.

**Done when:** each flow has a test from first button to posted record, a test that "Cancel"
leaves nothing, a test that a packer cannot post a purchase, and a test that two chats in flows at
once do not mix; the pilot shop can run a day's buying and selling without the website.

**The pilot can start here.** The reviewer tells the owner, and Catch N Go is set up on a trial.

## Part 8: trips and shares (`trips`)

Tables: `biz_assets` (kind boat, field, other; name; its usual share plan, for example boat 2,
captain 2, each crew 1), `biz_trips` (asset, name, from, to, status open / settled / void, the
owner's cut as a percentage before shares or none, what happens to a loss, note),
`biz_trip_members` (the asset itself or a worker, role, share units, the amount at settlement),
`biz_trip_outputs` (item, quantity, price per unit, to the shop's own stock or sold to a person,
the document it made).

Build:

- A trip: who went, with share units filled from the asset's usual plan and changeable for this
  trip (equal, or more for the captain or anyone else; the asset takes shares too).
- Expenses for the trip (part 6's expenses with the trip set).
- What came back, by item, quantity and **the price for this trip**. Taken into the shop's own
  stock, it is received at that price and booked as trip income. Sold to someone else, it is an
  invoice.
- **Settling:** income less expenses is the profit. The owner's cut, if set, comes off first.
  The rest is divided by share units; rounding left over goes to the asset. Workers' shares are
  booked as owed to them (shares owed); the asset's share stays the owner's profit. The settlement
  page shows every figure before the owner confirms, and after that the trip is fixed.
- **A trip that loses money:** the shop chooses once, and can change per trip: the owner carries
  the loss (default), or it is carried into that asset's next trip as an expense.
- Paying shares: payments to workers against shares owed; a worker's statement lists their trips.
- A settlement sheet per trip that prints and can be shared with the crew.
- Telegram flows: **New trip**, **Trip expense**, **Catch** (add what came back), **Settle** (shows
  the figures; owner only), **My share** for a worker who connected Telegram.

**Done when:** tests cover equal shares, weighted shares, an owner's cut, a loss under each rule,
rounding that adds up to the profit exactly, a member changed before settlement, and a settled
trip refusing changes; the same pages read "Harvest", "Field" and "Crop" for a farm.

## Part 9: processing (`processing`)

Tables: `biz_batches` (date, location, note, status), `biz_batch_lines` (in, out or waste; item;
quantity; unit cost; value).

Build: a batch takes items out and puts other items in. The cost of what went in is spread over
what came out by weight, or by a share the shop sets per output; waste carries no cost. The page
shows the yield (weight out over weight in). Posting issues the inputs and receives the outputs in
one transaction. Telegram flow: **Processed**.

**Done when:** the value in equals the value out to the laari; a void restores both sides; a batch
whose inputs are not in stock follows the shop's "below zero" setting.

## Part 10: listings follow real stock

The riskiest part. Read every place the marketplace changes `products.stock_quantity` and
`product_variants.stock_quantity` first, and list them in the pull request.

Table: `biz_item_listings` (item, product, variant, how many of the item's units one listing unit
is: a "1 kg pack" of an item counted in kg is 1.000; a "5 kg box" is 5.000).

Build:

- Linking on the item's page, for the shop's own products.
- **Business tools is the master for a linked listing.** After any stock move of a linked item, a
  queued job sets the listing's stock to the whole number of listing units the level allows. The
  Seller Centre's own stock boxes for a linked listing are read-only, with a link to the item.
- **From the marketplace:** when an order takes stock from a linked listing, the item is issued by
  the same amount; when a cancel or a return puts it back, it is received back. Both through
  events, after commit, with a `key` made from the order line so a repeat changes nothing.
- A paid order with linked lines appears under `selling` as a sale that cannot be edited
  (customer, lines, iruali's commission as an expense, the money as "owed by iruali" until the
  payout). The payout clears it.
- A nightly comparison of every linked listing with its item; a difference is reported, not
  silently fixed.

**Done when:** tests cover an order, a cancel, a return, two orders at once for the last units, a
listing unlinked with orders open, a variant listing, and a failure inside Business tools leaving
the order untouched; checkout's own tests pass unchanged.

## Part 11: workers and pay (`staff`)

Build on people flagged as workers: wages due for a period (an expense, booked as wages owed),
advances (a payment before anything is due; the worker then owes it back), bonuses and deductions,
payments, and each worker's statement (wages, shares from trips, advances, paid, balance). A list
of what is owed to all workers. Telegram flow: **Paid a worker**; **My pay** for a connected
worker. New Seller Centre roles in `config/shop_staff.php`: storekeeper (stock, counts,
processing), buyer (purchases), sales (invoices, getting paid), accountant (everything in money
and reports, read-only elsewhere). Owner-only: settling a trip, closing the books, money in and
out by the owner, Business tools set-up.

**Done when:** an advance larger than the next wage carries over; each role opens only its pages
on the website and in Telegram (a test per role).

## Part 12: trade connections (`connections`)

Tables: `biz_links` (the shop's person, the other iruali account or shop, status invited / linked
/ ended, the invite code's hash), `biz_inbox` (for whom, from which shop, what: a bill or a
payment to confirm; status waiting / confirmed / questioned; note).

Build:

- Inviting a supplier or customer by a link or their phone number; they accept when signed in.
- A posted invoice to a linked customer lands in the customer's inbox as "Bill from X". Confirming
  it makes their purchase (for a shop with `buying`), with each of the seller's items matched to
  one of theirs the first time and remembered. A customer with an ordinary account, not a shop,
  sees and confirms it under My Account.
- A payment recorded by one side asks the other to confirm it.
- "Questioned" opens a message thread on the document (the existing messaging).
- Each side's page for the other shows both balances, "by my records" and "by theirs", and what
  differs.
- A "Trades on iruali" mark on a shop's public page: only the count of confirmed connections and
  since when. Never another business's figures.

**Done when:** two shops in a test trade without typing anything twice; neither can read the
other's books beyond the shared documents (the isolation test, extended); ending a link keeps each
side's own records.

## Part 13: finishing

- **Export and leaving.** A shop downloads everything (CSV files in one archive) at any time,
  read-only included. A shop that closes keeps read-only access for 90 days.
- **Help.** A Seller Centre help page per feature, in both languages, with a worked example for a
  boat, a farm and a shop.
- **Seller Terms addition** (draft for the owner to have checked): the fees, read-only on
  non-payment, the shop owns its records, iruali's staff open them only to help when asked, and
  what is kept after leaving. A new terms version, agreed as the existing ones are.
- **Admin:** how many shops use each feature, charges due and paid by month, and an "open as
  support" view of one shop's Business tools that is read-only and written to the audit log.
- `docs/FEATURES.md` gains a Business tools chapter; `docs/LATER.md` lists what was left out.
- A last pass at 390 px over every Business tools page in both languages.

**Done when:** the reviewer has run the whole of Catch N Go's month from the plan (trips, buying
from other boats, processing, wholesale invoices, payments, shares paid) on the test site and
`business:check` passes at the end.

---

## For the reviewer

For each part: read the diff against its "Done when"; run the suite and `business:check`; open
every new page at 390×844 in both languages; try to reach another shop's record by changing an id
in the address; try each write with a read-only feature and with each staff role; for anything
that posts, void it and check stock and balances return exactly. Parts 1, 5, 8 and 10 get a second
look at the arithmetic with figures worked by hand. Merge only then, wait for the four checks on
`main`, and give the owner the pull request link and `bash ~/deploy-live.sh`.

Before part 2 is merged: `iruali:ready` passes on live with backups off the server.
