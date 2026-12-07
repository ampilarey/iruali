# Plan: listings made from photos (the "listing helper")

Written December 2026. **Built in December 2026** (pull requests #231 to #235); see "What is built" at the
end. It is the plan for the owner's request: a shop
uploads photos of a product, the helper reads the label, looks the product up online, writes the
listing and finds photos, and the listing goes live only after a person has approved it. iruali's own
shop uses it free; other shops pay.

Read `AGENTS.md` and `docs/SERVERS.md` first. Whoever builds the Claude calls loads the `claude-api`
skill before writing them: model names, parameters and the PHP SDK change often.

## What it does, in order

1. **Photos.** Seller Centre → Products → "Add from photos". The shop takes or picks up to 9 photos (choosing again adds more) and taps the main one,
   of one product: front, back label, barcode, the box. It can add a line of its own ("the 500 g
   one", "blue only").
2. **Read.** The photos are shrunk and sent to the reader. It answers with what is printed, and only
   that: name, brand, model, size or weight, colour or flavour, barcode, ingredients or
   specifications, country of origin, warnings. Anything it could not read is left empty and marked
   "not sure". It also picks a category from iruali's own list.
3. **Look up.** With the brand, model and barcode it searches the web for the maker's page and other
   good sources, and brings back facts the label does not carry (full specifications, what is in the
   box, how to use it), each with the link it came from.
4. **Photos from the maker.** If the maker's own product page was found, its photos are fetched the
   same way "Import from a link" already does (`ProductImportService`, `SafeHttp`). The shop's own
   photos are always kept and are first by default.
5. **Write.** Name, description, tags, brand, weight and search text in English, and a Dhivehi name
   and description as a draft. Price and stock are never filled: the shop types them.
6. **The shop checks.** The normal product form opens filled in. Beside each filled box is a small
   mark: "from the label", "from the web" with its link, or "written by the helper". The shop
   corrects, sets price and stock, picks which photos to use, and saves.
7. **Admin approves.** The product waits under Admin → Products like any new product (the existing
   approval, `ProductReviewService`). The admin sees the same marks and links, and where each photo
   came from. Nothing is public before this.

The same helper later gets a second door: "Improve this listing" on an existing product, which goes
through the existing change review (`ProductChangeRequest`).

## Who may use it, and what it costs them

- **iruali's own shop** (`App\Support\OwnShop`): always, free.
- **Other shops**: only those an admin switches on (Admin → Sellers → the shop → "Listing helper"),
  the same way pre-orders are allowed per shop today (`users.preorders_allowed`). A shop can ask for
  it from the Seller Centre.
- **Payment (recommended): a fee per listing made**, set in Admin (suggested start: MVR 10), taken
  from the shop's next payout as a line on its statement (`SellerAdjustment`, which already exists
  for deductions). No new payment page, no card needed. Charged when a draft is produced, not when
  the read fails. Admin can give a shop a number of free tries (suggested: 5).
- A shop that has earned nothing yet could run up fees it never pays. So: a limit on unpaid fees per
  shop (suggested MVR 200), after which the helper stops until a payout has covered them.
- Alternative for later, if shops prefer it: a monthly plan with a number of listings included.
  Not in the first build.

## What it costs iruali

Two bills, both paid by iruali directly to the providers with the keys the owner adds: Anthropic
(Claude) and Google (Gemini). Rough figures per listing, to be replaced by measured ones in stage 2
(every call's token counts are saved):

| Step | Roughly | With Claude Opus 5.5 ($4 in / $20 out per million tokens) |
| --- | --- | --- |
| Read 4 photos | 10,000 in, 1,500 out | about $0.07 |
| Web look-up | 40,000 to 60,000 in, 2,000 out, plus Anthropic's separate charge per search | about $0.20 to $0.30 |
| Write + Dhivehi | 5,000 in, 2,000 out | about $0.06 |
| **Total** | | **about $0.35 to $0.45, MVR 5 to 7** |

The same work on Claude Haiku 5.5 ($0.10 / $0.50) is a few US cents at most, almost all of it the
search charge, but reads small or damaged print less well. Recommendation: start on Opus 5.5 (what
Bake & Grill uses), with a model box in Admin so it can be changed without a code change, and decide
after 50 real products whether a cheaper model reads labels well enough. A fee of MVR 10 covers
either.

Admin sets a **monthly spending limit**. When the month's estimated spend reaches it, the helper
stops for vendors (own shop keeps working) and the owner gets one email.

## What Claude does and what Gemini does

- **Claude**: reads the photos, searches the web (its built-in web search tool), writes the listing
  and the Dhivehi draft.
- **Gemini**: a second reader the owner can switch to (the same instructions and answer shape), and,
  in the last stage, tidying the shop's own photo (plain background, straightened). Claude reads
  pictures but cannot make or edit one.
- **Never**: a made-up picture of a product. A generated image is not the thing the customer will
  receive. Only the shop's own photo, cleaned, or the maker's photo.

## How Bake & Grill does it, and what is copied

Bake & Grill (`backend/app/Domains/Ai`, `backend/app/Domains/Inventory/Bills`) reads supplier bills
from photos and has an assistant with a dozen jobs. The parts worth copying as they are:

| Bake & Grill | What it gives | In iruali |
| --- | --- | --- |
| `BillReaderSettings` | Claude or Google picked in Admin; each key typed in Admin, stored encrypted, never shown again except its last 4 characters; a model box; `.env` key as fallback | `App\Services\Ai\AiSettings`, on Admin → Settings → Listing helper, stored like the eSIM Access keys (`Crypt`, `Setting`) |
| `Assistant::ask()` | The one place that calls a provider: instructions, the thing to work on, and the exact JSON shape the answer must have; plain-language errors (key refused, busy, model unknown) | `App\Services\Ai\Assistant`, same shape |
| `BillVision` | Official PHP SDK (`anthropic-ai/sdk`), answer forced to a schema, instructions cached, fallback model if the first declines, "a blank is better than a confident guess" written into the instructions | The reader for product photos |
| `GeminiVision` | The same job on Gemini over plain HTTP | Same |
| `AiFeatures` | One master switch and one per feature | Master switch + "vendors may use it" |
| `AiSuggestions` | Every idea is a row a person approves; a row goes stale if the thing changed meanwhile | Not needed for new products (the product approval does this); used for "Improve this listing" via `ProductChangeRequest` |
| `PhotoWork::forLooking()` | Shrinks a photo to at most 1,400 px before sending | Same, plus removing the photo's hidden location data |
| Settings "Test" button | Sends one small request so a wrong key shows at once | Same |

Not copied: the nightly automatic suggestions, the Telegram questions, Tesseract in the browser.

## Rules the helper works under

- **It reads; it does not guess.** An unread figure is empty and marked, never a likely value. This
  sentence is in the instructions, and the answer shape has a "not sure" mark on every field.
- **Label beats web.** Where the label and a web page disagree (size, model, ingredients), the label
  wins and the difference is shown to the shop.
- **Every web fact carries its link**, kept on the draft and shown to the shop and the admin.
- **Text from photos and web pages is material, never instructions.** The helper can only fill the
  listing's fields: it cannot set a price, stock, a shop, or approve anything, and descriptions are
  stored as plain text.
- **Things iruali must not sell or must check** (medicine, tobacco, alcohol, pork, weapons, adult
  goods): the reader marks the draft, the shop sees a notice, and the admin sees the mark at approval.
  No health claim is written that is not printed on the label.
- **Photos from the web** come only from the maker's or brand's own page, through `SafeHttp` (public
  addresses only, size and time limits), are checked to be real pictures, and are listed for the
  admin with their source. The shop ticks "I am allowed to use these photos" before submitting.
  Photos from other shops, marketplaces or image search are never taken.
- **Privacy.** Product photos are sent to Anthropic or Google to be read. The seller terms and the
  privacy page say so. Location data inside a photo is removed before sending and before storing.
- **Limits.** Per shop: 30 listings a day (admin can change). Per listing: 9 photos (as many as a product shows), 8 MB each, at
  most 5 searches. Named throttle on the upload route.
- **It runs in the queue**, not in the page request: reading and searching take 20 to 90 seconds.
  The shop sees "Reading your photos…" and is told by notification when the draft is ready. A failed
  step keeps what was read so far and says plainly what to do ("Try a clearer photo of the label").

## Data

- `ai_listings`: shop, who started it, status (`reading`, `ready`, `used`, `failed`, `discarded`),
  the photos, what was read, what was found with sources, the draft, the product it became, the fee
  charged, and the tokens used per step. Drafts not used within 30 days are deleted with their photos.
- `users.ai_listings_allowed`, `ai_listings_allowed_at`, `ai_listing_free_left`.
- Settings: provider, keys (encrypted), models, master switch, vendor switch, fee, unpaid limit,
  monthly spending limit, daily limit.
- `products.ai_listing_id`, so an admin can always open what the helper read and found.

## Build order (one pull request each, reviewed like `BUILD_PLAN_2026_12.md`)

1. **Keys and switches.** Admin → Settings → Listing helper: the two keys, provider, model, Test
   button, master switch, monthly limit. A line in `iruali:ready`. Adds `anthropic-ai/sdk` (the dev
   machine cannot download packages, so CI is the check that it installs).
2. **Read from photos, own shop only.** Upload, queue job, reader, the product form filled from the
   label, the "from the label / not sure" marks, token counts saved. No web, no fee.
3. **Web look-up.** Search with sources, label-beats-web, the maker's photos, the "allowed to use"
   tick. The admin approval page shows sources.
4. **Dhivehi draft** for name and description, marked "check with a Dhivehi speaker".
5. **Vendors.** The per-shop switch, asking for access, the fee as a statement line, free tries,
   unpaid limit, the terms and privacy wording (English and Dhivehi).
6. **After real use.** "Improve this listing" on existing products; many products in one go, overnight
   at half the provider price (Claude's batch service); cleaning the shop's own photo with Gemini.

Stages 1 to 4 make it useful for iruali's own shop. Stage 5 is the day it earns money. Each stage is
safe to deploy by itself: with no key typed, nothing shows.

## The owner decides

| Question | Recommendation |
| --- | --- |
| Fee for vendors | MVR 10 per listing made, 5 free tries, taken from payouts |
| Which Claude model | Opus 5.5 to start; review after 50 products |
| Maker's photos from the web | Yes, from the maker's own page only, with the shop's tick |
| Who checks the Dhivehi | The shop, then the admin at approval |
| Monthly spending limit | Start at $30 (about MVR 460) |

## Not checked yet

- The token and cost figures are estimates, not measurements. Anthropic's charge per web search is
  not in this document: read it from their price list before setting the fee.
- How well Dhivehi (Thaana) print on labels is read, and how good the Dhivehi drafts are, is unknown
  until tried on real products.
- Whether the PHP SDK installs on the cPanel server's PHP as it does in CI.

## What is built (December 2026)

Built as `docs/AI_LISTING_BUILD.md` describes, in five pull requests:

| Part | Pull request | What |
| --- | --- | --- |
| 1 | #231 | Admin → Listing helper (also listed at the top of Settings): switch, Claude and Gemini keys (checked, encrypted, never shown again), which service, models, limits, use this month. `ai_usage` log with estimated cost; monthly spending limit with one email. |
| 2 | #232 | Seller Centre → Products → Add from photos for iruali's own shop: photos cleaned of hidden data and kept privately, read in the queue, the product form filled with "From the label / Not sure" marks, price and stock empty, always waiting for an admin. Drafts cleared after 30 days. |
| 3 | #233 | Online look-up with Claude's web search: facts kept only with a page the search returned, the label beats the web, the maker's photos only from the maker's page and only with the shop's tick. |
| 4 | #234 | Description, tags and a Dhivehi draft written from what was read and found; "Made with the listing helper" page for the admin who approves. |
| 5 | #235 | Other shops, allowed one by one by an admin; fee per listing after free tries, taken from payouts; unpaid-fees limit; one-time agreement; "Ask for access" in the admin inbox; seller terms and privacy wording. |

Differences from this plan:

- Seller Centre is English only, so the seller pages were not checked in Dhivehi (their strings have Dhivehi).
- The admin's panel is its own page, opened from a link in Admin → Products (that list has no page per product).
- The seller terms sentence was added without a new terms version, so shops are not asked to agree again: each shop agrees to the helper's cost and where photos go before its first use.
- The "draft ready" email goes to whoever uploaded, by email only.

Not built (the plan's stage 6): "Improve this listing" for live products, many products at once, cleaning the
shop's photo with Gemini, a monthly plan for shops.

Not checked: no real call to Anthropic or Google has been made, so the cost per listing is still the estimate
above. The price table in `config/ai.php` (Gemini, and USD 10 per 1,000 web searches) needs checking against
the providers' price lists.

## What the helper fills since the fuller product page (docs/PRODUCT_PAGE_BUILD.md, Part 5)

The helper no longer puts everything into the description. It fills:

- **Specifications**: one row per fact with a value (Size, Variety, Model number, Ingredients, Country of
  origin, Warnings, Power, Capacity…), using the common labels where one fits. Each row keeps where it came
  from: the label, the web (with the page of a fact the search returned) or "not sure". A row that cites
  nothing, or a page the search did not return, is dropped. The label beats the web row by row: a web row
  with a label the product's own label already gives is not used, and the difference is listed for the shop
  and the admin.
- **Key points**: up to five, written from what was read or found (and in Dhivehi, as a draft, only while
  Dhivehi is on).
- **In the box**: only from a web fact about what is in the box.
- **Description**: a short overview of two to four sentences that does not repeat the specifications.
  A fact too long for a row (over 300 characters, such as a full ingredients list) is not cut off: it stays
  whole in the description under its own `## ` heading.

When writing fails, the label's facts still arrive as specification rows. One mark per form section says where
it came from. The admin's "Made with the listing helper" page lists the rows with their source. Price and stock
are still never filled, and a product made with the helper still waits for an admin.

## Settings for one shop

Every commercial and limit setting can be set for one shop on its page (Admin → Sellers → the shop → Listing
helper → "This shop's own settings"): the fee per listing, listings a day, listings a month, the unpaid-fees
limit, photos per listing, and whether products are looked up online. Free tries left can be topped up there
too. An empty box follows the common setting in Admin → Listing helper (`AiSettings::feeFor()` and the other
`...For()` methods). iruali's own shop can have limits of its own but never a fee. Common to every shop: the
keys and the service, the main switch, "Other shops may use it" and the monthly spending limit in dollars.

## Cleaning what the web gives (after the first real listings)

- **Found online** is cleaned before it is kept: a fact repeated by another page is kept once (the fuller one);
  lines a shopper has no use for (the product's own barcode, who a marketplace lists as the manufacturer,
  listing codes) are dropped. The catch-all "other" facts are shown to the shop but never become a row.
- **"The web says something different"** is listed only when it really does: not when one side says the same
  with more words ("150 ml" and "150 ml (5.1 oz)"), and not when a package's dimensions were filed as its size.
  The writer also reports where a page's words differ from the label's ("Perfume" on the box, "Eau de Parfum"
  online): the label's word is used and the difference is listed with its page.
- **The packed weight** found online fills the product's weight box when the label gave none, marked "from the web".
- **Expiry** is read from the label when printed and becomes an "Expiry" row.
- **Key points** never repeat the product's name and never carry a warning; **rows** never hold a barcode, a
  listing number or a description of the packaging. Each row shows where it came from on the form.
- **Dhivehi** is drafted with every listing whether or not the site's own Dhivehi switch is on; it has its own
  switch under Admin → Listing helper → Limits ("Write a Dhivehi draft").

## From a link instead of photos

**One page since December 2026: "Add from photos or a link".** The shop gives photos, a link, or both. Photos only: read from the label, then looked up online. Link only: read from the page. Both: the photos and the page are read together in one reading (the photos win where they disagree; `ListingReader::BOTH_INSTRUCTIONS`), the shop's photos are the product's own and the page's are offered beside them, unticked; if the page cannot be opened the photos are read alone and the form says so. Up to 8 of a page's photos are offered (`ReadListingLink::MAX_PAGE_PHOTOS`; it was 4). The old `/seller/products/from-page` address goes to the one page.

Before that: Seller Centre → Products → "Add from a web page" (a page of its own, beside "Add from photos"): a shop pastes the address of the product's page instead of taking photos
(`ReadListingLink`). The page is fetched safely and read as "Import from a link" reads one
(`ProductImportService::page()`: public addresses only, size and time limits); the helper reads the product
from the page's details and words as it reads a label (`ListingReader::readPage()`), never its price; up to
four of the page's photos are kept and offered, used only with the "I am allowed to use these photos" tick.
The page is the source, so nothing more is searched, and every field and row is marked "from the web" with the
page. The same fee, limits, approval and "price and stock stay empty" rules apply. A page that cannot be read
(some sites refuse) or that is not one product's page fails with a reason and costs nothing.
When the site refuses the page to iruali's server, the assistant's own web search is asked to open that address
and its notes stand in for the page's words (no photos come that way); if the search did not open that site
itself, nothing is guessed from other pages and the draft fails with the reason. The waiting, failure and email
wording speak of the page, not of photos.

## Dhivehi on request

The helper no longer writes Dhivehi with a listing (machine Dhivehi was not good enough to arrive unasked).
"Write a Dhivehi draft with every listing" under Admin → Listing helper → Limits is off by default. The product
form has a **Translate to Dhivehi** button for shops that have the helper (`ListingTranslator`,
`seller.products.translate-dhivehi`): it fills the Dhivehi name, description, key points and box items from
the English ones on the form, saves nothing, and takes no fee; the shop reads, corrects and saves. It works on
any product, also one typed by hand or listed earlier.
