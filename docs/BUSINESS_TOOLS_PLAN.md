# Business tools: what it is and why

**Status: proposed. Nothing is built until the owner approves this plan.** The work itself, part by
part, is in `docs/BUSINESS_TOOLS_BUILD.md`.

## What the owner asked for

Sellers on iruali should be able to run their whole business on iruali, not only sell on it:
stock, buying, selling, accounts, staff and reports, managed mostly from Telegram. It must work for
any kind of seller (fishing, farming, a shop, food making), and it should connect sellers with the
businesses they buy from and sell to, so both sides see the same records and trust the platform.
iruali sells these tools to sellers, priced per feature, one-time or monthly, switched on by an
iruali admin. During a trial the admin sets the price to zero.

The first seller is Catch N Go: a fishing boat with crew paid by shares, a fish freezing and
processing factory that buys from its own boat and from other boats (often paying later), and
retail and wholesale sales, some on invoice.

## Is it a good idea inside iruali?

Yes, with conditions.

**Why it is a good idea**

- **It is what makes sellers stay.** A seller who keeps stock, debts and accounts on iruali does
  not leave for another marketplace.
- **The link is the advantage.** A sale on iruali's storefront can reduce the seller's real stock
  and appear in their sales and profit without retyping. A separate product cannot do this without
  copying data back and forth.
- **iruali already has the foundations:** shops, shop staff with roles (`config/shop_staff.php`),
  the shop Telegram bot with buttons, optional GST per shop (`ShopTaxProfile`), business
  verification, payouts that can carry deductions (`SellerAdjustment`), and one paid add-on already
  authorised per shop by an admin (the listing helper, `App\Services\Ai\AiAccess`).
- **Two working models to copy designs from:** Rihla sells features per company with On / Off /
  Read-only switches (`app/Support/CompanyFeatures.php` there). Bake & Grill has a stock ledger,
  purchases, payables, pay-later customers, expenses and a permission-aware Telegram bot
  (`backend/app/Domains/` there). Neither can be copied as code: Rihla's switches are not linked to
  payment, and Bake & Grill is built for one restaurant.
- **The connection between businesses is new value.** When a boat owner and a factory, or a farmer
  and a resort buyer, are both on iruali, one side's invoice is the other side's bill, and both see
  the same balance. This is the part no spreadsheet gives them.

**The conditions**

1. **Backups off the server first.** Today `iruali:ready` fails on "Database backup": copies are
   kept only on the same server. iruali must not hold other businesses' books until that passes.
2. **Kept apart from the marketplace code.** Its own folder, its own tables, its own tests, behind
   a switch that is off until an admin turns it on for a shop. A fault in it must not break
   checkout.
3. **Built in parts, reviewed before each merge.** Money features must be exactly right. The
   builder does not merge its own work (see the build file).
4. **A real pilot before selling it.** Catch N Go uses it first, on a trial at price zero.
5. **The owner accepts the support work.** Sellers who pay for software expect help.
6. **Terms checked by a person.** Selling software to businesses, and holding their records, needs
   an addition to the Seller Terms (who owns the data, what happens when a seller leaves). The
   plan drafts it; a lawyer or accountant should read it.

**What it is not**

- Not a full accounting package for auditors. It keeps correct books underneath and gives plain
  reports and an export an accountant can use. It does not file tax returns.
- Not payroll law. It records wages, advances and shares; it does not work out pension or tax.
- Not advice. GST figures are records; the seller confirms them with their accountant.

## Inside iruali, or a separate app: the difference

| | Inside iruali ("Business tools") | A separate app |
|---|---|---|
| Sign-in | The seller's iruali sign-in | A second account and password |
| Where | A section of the Seller Centre | Another website or address |
| Stock and online sales | One record: an iruali order reduces real stock | Two records copied between systems; they can disagree |
| Fees | Taken from the seller's payout, or by transfer | A separate billing system to build |
| Telegram | The same iruali bot, more buttons | A second bot |
| Connecting buyers and sellers | Both sides are already iruali accounts | Each business must join again |
| Risk to the shop side | Managed by keeping the code and tables apart | None, but everything above is lost |
| Cost to build and run | One site, one server, one deploy | Two of everything |

Decision (owner, 2026-12-08): **inside iruali, as "Business tools".**

## Decisions already made

- Name: **Business tools**, a section of the Seller Centre.
- **Price per feature**, set by an admin for each shop: one-time or monthly. A trial is the same
  feature at price zero until a date.
- **Not only fishing.** General tools first; industry parts are add-ons. A shop picks its kind of
  business once and gets matching words, units and examples.
- **GST is optional** per shop (the shop's existing GST setting).
- **Staff see what their role allows**, on the website and in Telegram.
- **Profit sharing is flexible:** shares per person can be equal or weighted, the boat (or field)
  takes shares too, and each trip can differ.
- **The price the factory pays for fish varies** by trip, by fish and by boat. It is entered each
  time.
- **Catch N Go's own rules (its owner, 2026-12-08):** when a trip loses money the boat owner carries
  the loss, and the owner takes no cut before the shares: only the boat's shares. These are the
  defaults for every shop; the other choices stay available for sellers who work differently.

## The features (what an admin can switch on)

General, for every kind of seller:

| Key | Name | What the seller gets |
|---|---|---|
| `people` | People and businesses | Suppliers, customers and workers in one list, with what each owes or is owed. Always on with any other feature; no price of its own. |
| `stock` | Stock | Items in kg, litres, pieces or any unit; every movement kept; stock counts; waste; low-stock alerts; iruali listings follow real stock. |
| `buying` | Buying | Purchases from suppliers, what the seller owes, payments, due dates, supplier statements. |
| `selling` | Selling on invoice | Invoices for sales made outside the storefront (wholesale, phone, harbour), pay later, what customers owe, reminders, statements. iruali orders appear here by themselves. |
| `money` | Money and reports | Cash and bank accounts, expenses, profit report, what I owe and am owed, stock value, GST report when the shop is registered, export for an accountant. |
| `staff` | Workers and pay | Workers, wages, advances, what each worker is owed and has been paid. |

Add-ons:

| Key | Name | What the seller gets |
|---|---|---|
| `processing` | Processing | Turning one item into others (whole fish into fillets, harvest into packed goods) with weight lost and the cost carried over. |
| `trips` | Trips and shares | A boat trip or a harvest: who took part, expenses, what was caught or picked, what it sold for, the profit, and each person's share by share units. |
| `connections` | Trade connections | Linking a supplier or customer to their own iruali account: invoices arrive as bills to confirm, both see one balance. |

`connections` should stay free: every connected business brings another business onto iruali.

## How selling a feature works

1. A seller opens Seller Centre → Business tools and sees every feature, what it does, and "Ask
   iruali to switch this on".
2. An admin opens Admin → Business tools → the shop, sets each feature to On, Read-only or Off,
   with its price, one-time or monthly, and optionally a trial end date (price zero until then).
3. A monthly feature makes a charge each month. The charge is taken from the shop's next payout
   when there is one, or the seller pays by transfer and the admin records it.
4. A charge unpaid after the grace period turns the feature to Read-only: the seller still sees
   and exports everything but cannot add or change. Paying turns it back on. Nothing is deleted.
5. Every change is in the audit log: who switched what, when, and at what price.

This fixes Rihla's two gaps: a feature there has no price or paid-until date, and payment and the
switch are not linked.

## How the pieces fit Catch N Go

| His work | Feature |
|---|---|
| Sells fish on iruali | The storefront (today), with listings following factory stock (`stock`) |
| Boat trips, crew, trip expenses, catch by type and kg, profit split | `trips` |
| The factory buys the catch from his own boat at that trip's price | `trips` posts a purchase into `buying` and stock into `stock` |
| Buys from other boats, pays later, tracks what he owes | `buying` |
| Factory stock, raw and processed | `stock` and `processing` |
| Wholesale and retail on invoice, some paying later | `selling` |
| Factory manager and staff with their own access | Shop staff roles |
| Daily work from Telegram | Buttons and guided entry in each feature |
| Boat owners who also join iruali see the same records | `connections` |

## How the same tools fit a farm

| Farm work | Feature |
|---|---|
| A harvest: workers, costs (seed, fertiliser, fuel), crop by kg, shares for landowner and workers | `trips` (worded as "Harvest") |
| Buying seed and supplies on credit | `buying` |
| Packing and grading produce | `processing` |
| Selling to resorts and shops on invoice | `selling` |
| A resort buyer on iruali confirming deliveries and balances | `connections` |

## Risks, and what the plan does about each

| Risk | What the plan does |
|---|---|
| One shop sees another shop's records | Every table carries the shop's id; every query goes through one scope that returns nothing when no shop is set; a test checks every model |
| Wrong money figures | One place writes stock, one place writes the books; each entry must balance; tests on every posting; documents are corrected by a reversing entry, never edited after posting |
| The marketplace slows down or breaks | Separate folder and tables; nothing in checkout calls Business tools directly; the link from an order runs after the order is saved and cannot fail it |
| Data lost | Off-server backups are part 0; a seller can export everything |
| Sellers stop paying | Read-only, never deletion |
| Too big to finish | Fourteen parts, each useful and safe to deploy by itself; the pilot can start after part 7 |
| Shared hosting | Lists are paged; reports read totals, not every row; the plan notes when to move to a larger server |

## What is left out for now

Kept in `docs/LATER.md` when the build starts: barcode scanning, several warehouses with
transfers between islands, attendance and shift rosters, pension and tax on wages, bank feeds,
price lists per customer, standing orders, a public "trusted trader" score, reading supplier
bills from a photo.
