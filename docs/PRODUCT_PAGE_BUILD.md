# Build plan: a fuller product page (specifications, key points, in the box, accessories, videos)

For whoever builds this (written to be handed to another model). The owner compared iruali's product
page with Amazon's and B&H Photo Video's and asked for what is missing, and for the listing helper to
fill the new parts. Read `AGENTS.md`, `docs/SERVERS.md` and `docs/AI_LISTING_PLAN.md` first.

## Where things stand (read these before writing anything)

- The product page: `resources/views/products/show.blade.php`, data from
  `Customer\ProductController::show`. Today it has: a photo gallery, **one** video
  (`products.video_provider` / `video_id`, `App\Support\ProductVideo`, `products/_video.blade.php`),
  "Key features" **cut automatically from the first five sentences of the description**, an
  "Overview" (the description as plain text), a "Specs" table of **eight fixed rows** (brand, model,
  SKU, department, weight, dimensions, sold by, ships from), frequently bought together, related
  products, more from this shop, recently viewed, reviews, questions and answers.
- The product form: `resources/views/seller/products/form.blade.php`,
  `App\Http\Requests\Seller\ProductRequest` (`productAttributes()`, `videoAttributes()`),
  `App\Services\ProductEditService`.
- **Edits to a live product are reviewed**: `App\Services\ProductReviewService` keeps a snapshot of
  the reviewed columns (`columns()`), compares, stages and applies them, and
  `resources/views/admin/products/change.blade.php` shows the differences. A new field that is not
  added there would go live without review, or be lost when an edit is approved.
- Other places a product's fields pass through: `BulkProductService::duplicate`,
  `ProductCsvService` (import and export), `Product::buildSearchText()`, `SeoService` (the product's
  JSON-LD), the compare page (`Customer\CompareController`), the listing helper
  (`App\Services\Ai\ListingReader`, `ListingLookup`, `ListingWriter`, `ListingDrafts`).

## Rules for every part

- One pull request per part, from `claude/repo-overview-ikzogd` to `main`, in order. Never push to
  `main`. Merge a part yourself (squash) **only after all three CI checks have run and passed on its
  head commit**, then restart the branch from `main`. Do not go on with a red check.
- Everything in `docs/BUILD_PLAN_2026_12.md` → "Rules for every task" applies (MariaDB for tests, Pint,
  Larastan level 5 with no ignores, `<script @nonce>`, named throttles, Dhivehi in `dv.json` for every
  customer- and seller-facing `__()` string, `npm run build` and commit `public/build/` after class
  changes, 390×844 with `scrollWidth` 390, migrations with `function (Blueprint $table) {}` closures).
- Larastan can be run locally: `scratchpad/stan/run.sh` (see the session notes); CI is still the judge.
- **Nothing a shop types is ever output as HTML.** Every new field is plain text: strip tags and
  control characters on the way in (see `ListingReader::text()`), escape on the way out.
- Every new field is optional. A product that has none of them must look **exactly as it does today**
  (the automatic key features and the eight fixed rows stay as the fallback). Existing tests of the
  product page must pass unchanged unless this plan says a thing changes.
- Phone first: the owner and most shops use a phone. Rows are added and removed with large buttons
  (44 px), one field per line on a phone, no drag and drop, no sideways scroll.
- No test may call Claude or Google (`Tests\Fakes\FakeAssistant`).
- Out of scope: pictures or HTML inside the description, video uploads (links only, as today),
  360° views, specification templates per category, accessories from other shops, sponsored rows.

## Part 1: specifications a shop can fill in

**Build**
- Migration: `products.specs` (json, nullable): a list of `{"label": "Capacity", "value": "1 L"}`,
  at most 40 rows, label up to 60 characters, value up to 300.
- `App\Support\ProductSpecs`: cleaning a submitted list (trim, strip tags, drop empty rows and rows
  with a label but no value, drop a repeated label, cap the count), and a short list of **common
  labels** offered as suggestions (`<datalist>`): Capacity, Size, Colour, Material, Power, Voltage,
  Screen size, Storage, Memory, Battery, Connectivity, Compatible with, Ingredients, Net weight,
  Country of origin, Warranty, Model number, Age range, Care instructions, Expiry. A label that is
  one of these is shown through `__()` (add the Dhivehi); any other label shows as typed.
- Product form: a "Specifications" section after the description: rows of label and value, "Add a
  row", "Remove" on each row, three empty rows to start. Works without JavaScript for the rows
  already there (the script only adds and removes rows).
- Save path: `ProductRequest` (rules + `productAttributes()`), `ProductEditService`,
  `ProductReviewService` (`columns()`, the form built from a payload, and the admin's list of what
  changed: show added, removed and changed rows by label), `BulkProductService::duplicate`.
- Product page: the Specs table shows the shop's rows **first**, then the fixed rows it has today,
  skipping a fixed row whose label the shop already gave (a shop's "Weight" beats the computed one).
  The four rows under "Key features" come from the same merged list.
- `Product::buildSearchText()` includes the values (so "1.5 L" finds the product); the JSON-LD gets
  them as `additionalProperty`; the compare page shows a row for every label any compared product has.
- CSV: export gains one `specs` column (`Label: value | Label: value`), and import reads it the
  same way. An empty cell leaves a product's specifications alone.

**Done when**
- Tests: rows are saved cleaned (tags stripped, empties dropped, capped); a product with none looks
  as before; the page shows the shop's rows then the fixed ones without a duplicate label; an edit to
  a **live** product's specifications waits for review, the admin sees which rows changed, and
  approving applies them while rejecting keeps the old ones; duplicate copies them; search finds a
  value; CSV round trip; the compare page shows them; a `<script>` typed as a value is shown as text.
- Form and page looked at on 390×844 with 0, 3 and 25 rows, in English and Dhivehi (the page).

## Part 2: key points and "In the box"

**Build**
- Migration: `products.highlights` and `products.in_the_box` (json, nullable), each
  `{"en": ["…"], "dv": ["…"]}`: up to 8 key points of 160 characters, up to 20 box items of 120.
- Product form: two sections, each a list of one-line boxes with "Add" and "Remove": "Key points
  (shown at the top of the page)" and "In the box". English, with a folded "Dhivehi" list for each
  (empty Dhivehi falls back to English on the Dhivehi page).
- Product page: "Key features" shows the shop's key points when there are any, otherwise the
  automatic ones as today. "In the box" is a new section after Specs with its own link in the
  page's section bar, shown only when filled.
- The same save path as Part 1 (request, edit service, review snapshot and change list, duplicate),
  and `buildSearchText()` includes both.

**Done when**
- Tests: the page shows the shop's key points instead of the automatic ones, and the automatic ones
  when there are none; "In the box" and its bar link appear only when filled; Dhivehi falls back to
  English; a live product's change waits for review and the admin sees it; duplicate copies them.
- Form and page on 390×844, English and Dhivehi.

## Part 3: a description with headings and lists, and more than one video

**Build**
- `App\Support\ProductText::render(string $text): HtmlString`: the description is still stored as
  plain text. On output every line is escaped first, then: a line starting with `## ` becomes a small
  heading, consecutive lines starting with `- ` or `• ` become one bulleted list, a blank line
  starts a new paragraph, anything else is a line of text. Nothing else is recognised: no links, no
  images, no HTML. Used for "Overview" on the product page (and wherever the full description is
  shown today with `nl2br(e(...))`: find them). Under the description box on the form, one line of
  help: "Start a line with ## for a heading, or - for a bullet point."
- The automatic key features (the fallback in Part 2) must skip heading lines and strip the list marks.
- Videos: `products.extra_videos` (json, nullable): up to 3 more `{"provider", "id"}` after the
  first one, which stays in `video_provider` / `video_id` so nothing existing breaks. The form's
  video box becomes up to four link boxes, each checked with the existing
  `App\Rules\ProductVideoUrl` and stored through `App\Support\ProductVideo`. The page shows the first
  as today and the others in a "Videos" row; none loads anything from the video site until it is
  pressed (as `products/_video.blade.php` does now; keep `ProductVideosTest` passing and extend it).
  Review snapshot, change list and duplicate as in Part 1.

**Done when**
- Tests: headings and lists render; `<b>`, `<script>`, a `javascript:` link and a Markdown link or
  image typed into a description all come out as plain text; a description with no marks renders as
  it does today; four videos save and show, a fifth is refused, a bad link is refused with the
  existing message; nothing is requested from a video site before a press; a live product's change
  to videos waits for review.
- Product page on 390×844 with a long formatted description and four videos.

## Part 4: accessories ("Goes well with")

**Build**
- Migration: `product_accessories` (`product_id`, `accessory_id`, `sort_order`, unique pair, both
  foreign keys cascading on delete).
- Product form (editing and creating): "Goes well with": the shop searches **its own** products by
  name or SKU (a small JSON endpoint with a named throttle, its own products only, never another
  shop's) and adds up to 8; each can be removed. Works on a phone: a search box, results as large
  rows to tap. A product cannot be its own accessory.
- Product page: a "Goes well with" row of product cards after "Frequently bought together", showing
  only accessories a customer could open now (the same visibility and island rules the page's other
  rows use: look at how `$relatedProducts` is built, and reuse it). Each card has its own
  "Add to cart" when it has no options, like the cards elsewhere.
- Review: the list of accessories is part of the reviewed snapshot (ids), shown to the admin by name.
  Duplicate copies the links.

**Done when**
- Tests: a shop can add its own products and not another shop's (a forged id is ignored); the limit
  of 8; not itself; the page shows only accessories that are live and reachable; a deleted accessory
  disappears without an error; a live product's change waits for review; the search endpoint returns
  only the shop's own products.
- Form and page on 390×844.

## Part 5: the listing helper fills the new format

Today the helper puts everything into the description. After this part it fills the new boxes.

**Build**
- `ListingWriter`: the answer's shape gains `highlights` (up to 5 short points), `specs` (rows of
  label and value) and `in_the_box` (items), and `highlights_dv` when Dhivehi is on. The instructions
  say: specifications are facts with a value (capacity, size, power, material, ingredients, country
  of origin, model number), one per row, using the common labels of Part 1 where one fits; key
  points are what a shopper wants to know first, each resting on something read or found; the
  description becomes a short overview (two to four sentences, may use `## ` and `- ` from Part 3)
  that **does not repeat** the specifications. The same rules as now: nothing that was not read or
  found, no health claim not on the label, no price.
- Where each row came from is kept: a specification or box item is marked `label`, `web` (with its
  page, from `ListingLookup`'s facts) or `unsure`. The web's `specifications` and `in_the_box` facts
  go to those boxes, not to the description. **The label still beats the web** row by row: a web row
  whose label the product's own label already gave is not used, and the difference is listed.
- `ListingReader::draft()` (the fallback when writing fails) also fills specifications from what was
  read (size, variety, model, ingredients, made in, warnings) instead of description lines.
- `ListingDrafts::fill()` puts them on the product form; the form shows the marks beside each
  section (one mark per section is enough: "From the label", "From the web" linking to the sources
  list, "Not sure: check this", "Written by the helper").
- The admin's "Made with the listing helper" page lists the rows with where each came from.
- `docs/AI_LISTING_PLAN.md`: a short section saying what the helper fills now.

**Done when**
- Tests (FakeAssistant): a draft fills key points, specification rows and box items on the form; a
  web row is dropped when the label has the same label, and the difference is listed; a row whose
  page was not in the search results never reaches the form; with the writer failing, the label's
  facts still arrive as specification rows; Dhivehi key points only while Dhivehi is on; price and
  stock are still empty; the product still waits for an admin.
- The existing listing-helper tests pass, changed only where the description's content moved.
- The filled form looked at on 390×844.

## After the last part

Write, for the reviewer, one list: each part's pull request number, what was not done or not
checked, and anything that differs from this plan and why. Add a short "Product page" paragraph to
`docs/SERVERS.md` only if something needs doing on the server (it should not).
