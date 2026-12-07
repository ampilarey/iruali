# Telegram for shops and for iruali's team: plan

Status (2026-12-01): **steps 1a and 1b are built.** Shops connect and get their business messages
(orders, cancellations, late orders, returns, disputes, messages, product reviews, low stock, bulk
quotes; payouts and verification to the owner only). Customers can connect too. iruali's team has a
**manager** role, each staff member's own alerts by role (Admin → My alerts), the shop oversight
alerts and the evening summary. Admin → Telegram holds the bot's token, the connections and the log.
Nothing runs until the token is saved there. **Phase 2, first part, is built too** (see "Phase 2" below).
**iruali.mv only:** test.iruali.mv gets no bot (owner's decision).

Built differently from the first plan: "shop slow to accept" is the existing **Late orders** team
alert; there is no separate pre-order event for shops (late pre-orders are in Late orders).

Decided by the owner on 2026-11-30: build to best practice (the recommendations below), shops use
Telegram to run their business, and **customers can connect Telegram too**. Most customers use Viber
and WhatsApp: see "Viber and WhatsApp" at the end.

## Why

Most shops and staff live on their phones. Email gets missed, and SMS costs money for each message.
Telegram is free and quick (a message arrives within about a minute: the background worker runs once
a minute). The plan has two parts:

- **Every shop** gets its own business notifications on Telegram: its new orders, its returns, its
  messages and so on. A shop never sees another shop's business.
- **iruali's management** (admin, manager and the staff roles) gets what it needs to oversee
  all shops, each person according to their role.

Email keeps working exactly as today. Telegram is an extra channel, never a replacement.

## What exists today

- One Telegram bot (token `TELEGRAM_BOT_TOKEN` in `.env`) posts **team alerts** to one staff group
  (Admin → Team alerts, 19 events), and can post approved social posts to a public channel.
- Shops get their business messages **by email only**, to the owner's account (new order, paid,
  cancelled, late, return, dispute, product reviewed, low stock, payout, bulk quotes, messages).
  Shop staff (Seller Centre → Staff) get no messages.
- Staff get team alerts by SMS if they tick events on Admin → Team alerts.

## How it will work

### One iruali bot for everyone

The owner creates **one** bot with @BotFather, once (for example `@iruali_bot`), and puts its token
on the server. Shops and staff never handle tokens, servers or chat ids.

### Connecting (one tap)

- In the Seller Centre (shops) or in Admin (staff), a **Connect Telegram** button opens the iruali
  bot with a one-time code (`t.me/iruali_bot?start=<code>`). The person taps **Start** and the bot
  replies "Connected to <shop name>". The code works once and expires after 15 minutes, so a
  forwarded link can't connect someone else.
- A shop can also connect a **Telegram group** (for example the shop owner and the packers) with an
  **Add to a group** button: Telegram asks which group, adds the bot and passes the code along
  (`?startgroup=<code>`). (A bot cannot read ordinary messages in a group, so typing the code there
  would not work.)
- The site asks Telegram, Telegram does not call the site: after pressing the button the page checks
  with Telegram every few seconds and shows "Connected" (and the scheduler checks once a minute for
  `/stop` and removed groups). No public address for Telegram to call, so the host's browser check
  cannot get in the way.
- To disconnect: a button on the site, or `/stop` to the bot, or remove the bot from the group.
  A staff member removed from a shop, or from iruali's team, is disconnected automatically.
  If someone blocks the bot or deletes the group, that connection is switched off and the shop's
  owner is told by email that Telegram notifications stopped.
- The site cannot take a person out of a Telegram group: when a shop removes a staff member, the
  page reminds the owner to remove them from the shop's group too.
- A group that Telegram turns into a "supergroup" gets a new id; the connection follows it.
- The only real bot is the one the button opens. The page says so (anyone can make a bot with a
  similar name).

### Shops

Shops already add their own people: **Seller Centre → Staff** (the owner invites a **manager** or a
**packer**, each with their own sign-in). Telegram follows those roles.

Who can connect for a shop:

| Who | Gets |
|---|---|
| Shop owner (own chat) | Everything they tick |
| Shop group | Everything the owner ticks for the group |
| Shop manager (staff) | Everything except money (earnings, payouts) |
| Shop packer (staff) | Orders to pack and send, pickups, stock, product questions |

What a shop can get (each one can be switched on or off, on the shop's notification settings page):

| Event | Example message |
|---|---|
| New order (paid, ready to prepare) | "New order ORD-AQHM… · 2 items · MVR 450.00 · to Hithadhoo. Open the order: <link>" |
| Order (or the shop's part) cancelled | "Order ORD-… was cancelled. Don't send it." |
| Order running late | "2 orders are late to start: ORD-…, ORD-…" |
| Return requested | "Return asked for on ORD-…: 1 item. Reply within 3 days." |
| Dispute opened | "A dispute was opened on ORD-…" |
| New message from a customer | "New message about Blue Mug from Aisha" (not the message text) |
| Product approved or rejected | "Blue Mug was approved and is on sale." |
| Low stock (daily) | "3 products are low on stock." |
| Pre-order stock due | "Pre-orders for Desk Lamp are due to ship." |
| Bulk quote request, accepted, message | "New bulk quote request for 50 × Blue Mug." |
| Payout paid (owner only) | "Payout of MVR 3,200.00 sent. Reference …" |
| Business verification reviewed (owner only) | "Your business verification was approved." |

Each message is short, with a link that opens the right page in the Seller Centre (sign-in needed).

**Customer details in shop messages:** first name and island only. The full name, address and phone
stay on the site, behind the shop's sign-in. (A Telegram chat can be forwarded, read over a
shoulder, or kept on a lost phone.)

### iruali's management

Each staff member can connect their **own** Telegram, and the existing **team group** stays.
What a person gets starts from their role's defaults and they can change it (Admin → Team alerts,
which grows a Telegram column next to the SMS one):

| Role | Default events |
|---|---|
| Admin | Everything |
| **Manager (new role)** | Everything about the business; not the site alerts unless ticked |
| Finance | New orders, bank slips to check, payment errors, refunds due, payouts due, GST return due, pre-order balances overdue |
| Support | Complaints and low ratings, disputes, returns, messages to iruali, reported messages, late orders |
| Catalogue | Products to review, new shop applications, item requests |

**The new manager role.** Today iruali's staff roles are admin, support, finance and catalogue. A
**manager** oversees every shop: all that support, finance and catalogue can open together (orders,
returns, disputes, complaints, messages, product approvals, shop applications, payouts, refunds,
analytics, the audit log), plus the Telegram log. Not for a manager: site settings, payment and SMS
settings, staff roles, sample data, legal pages, backups, and refunds to a customer's wallet (these
stay with admins). Like all staff, a manager needs two-step sign-in. Admins give the role in
Admin → Users.

Plus the current site alerts (site problem, backup failed, SMS limit, staff account locked) for admins.

New events for overseeing the shops:

| Event | When |
|---|---|
| Shop slow to accept | A paid order not started by its shop within the set hours (today it only tells the shop) |
| Shop cancels often | A shop cancels 3 or more orders in 7 days |
| Popular product out of stock | A product with sales in the last 30 days hits zero stock |
| Shop connections | A page for management: each shop, whether Telegram is connected, and when its last message was delivered |
| Daily summary (optional) | At a set time: orders, sales, cancellations, returns and open problems, per shop, for the day |

### Privacy and safety

- Messages carry the minimum (order number, amount, island, first name); everything else stays on
  the site behind sign-in.
- The privacy policy gets a line that shops and staff can choose Telegram notifications, and that
  these go through Telegram's servers.
- The bot only talks to people who connected with a valid code. It ignores everyone else.
- At night (the SMS quiet hours) messages that can wait (low stock, summaries, product reviewed)
  arrive silently; orders, payment errors and site problems still ring.
- A shop staff member gets only what their shop role allows. A shop never gets another shop's data.
- Everything that is sent is logged (who, what, when, delivered or failed), visible to admins, and
  pruned after 90 days like the SMS log.
- Telegram limits a bot to about 30 messages a second; the sending queue keeps under that.

## Phases

**Phase 1a: shops.** Connecting (owner, group, staff) and the order messages: new order,
cancelled, late, return, dispute, customer message. The log and the shop connections page.

**Phase 1b: the rest.** The other shop events, the manager role, staff personal alerts by role,
the oversight alerts and the daily summary.

**Phase 2, first part (built 2026-12-01):**

- **Start preparing** under a shop's new-order message moves the shop's part to "being prepared",
  exactly as the Seller Centre button does (`FulfilmentService::advance()`). It works for the person
  who pressed it only if they connected their own Telegram for that shop and may do it on the
  website (owner, manager, packer); in a group that means members who connected their own. Shown only
  on an order that can be started (paid, not waiting for stock rules that forbid it). In the audit
  log as that person, source Telegram.
- **Commands:** `/orders` (the shop's orders to pack or send), `/today` (the shop's paid orders and
  sales today: owner, group and managers; for iruali's managers and admins, the whole day's summary),
  `/help`, `/stop`.
- **Instant delivery:** saving the token asks Telegram to call the site (`/api/telegram/webhook`,
  checked with a secret) so buttons answer at once. Every ten minutes the site asks Telegram whether
  its calls arrive; if they fail (a host that blocks them) it switches back to asking every minute by
  itself. Admin → Telegram shows which is in use and has the switch.

Not built: approving products, confirming payments or refunds from Telegram. Those need the page in
front of the person (what changed, the slip, the amount), so they stay on the website.

**Phase 2, more (later): buttons inside Telegram.** For example
**Start preparing** under a shop's new order, **Approve / Reject** under a product to review, or
**Mark payment received** for a bank slip. Each button needs the same permission checks as the
website, so it gets its own plan and security review.

## Building it (technical)

1. **Connections table** `telegram_links`: `chat_id`, `chat_type` (private/group), `chat_title`,
   `user_id` (who connected), `shop_id` (null for iruali staff), `scope` (owner, group, staff,
   team), `events` (json), `active`, `blocked_at`, timestamps. A table for the one-time
   connect codes (hashed, 15 minutes).
2. **Reading from Telegram** (`getUpdates`, no webhook): `telegram:poll` from the scheduler every
   minute, and the connect page's own check (named throttle) while someone is connecting. Handles
   `/start <code>`, `startgroup` codes, `/stop`, the bot being removed from a group, a group's new id
   (`migrate_to_chat_id`) and "blocked by the user" errors. The update offset is kept so nothing is
   read twice. "Find my group" (team alerts) uses the same reader.
2a. **Manager role**: `config/staff.php` (`roles` and its route list), Admin → Users, the admin nav,
   `RoleAccessTest`-style tests that a manager cannot open the admin-only pages.
3. **A Telegram notification channel** (`App\Notifications\Channels\TelegramChannel`) and a
   `toTelegram()` on each shop and team notification, so each message is written once and sent
   by email and Telegram from the same place. Sent from the queue, after the database commit.
4. **Who gets a shop message** (`ShopRecipients`): the owner, the shop group and the shop staff
   whose role allows that event, each with the event switched on. Owner-only events (money,
   verification) never go to staff or the group.
5. **Shop settings page**: Seller Centre → Settings → Notifications gets the Telegram section
   (connect, connected chats, the event switches per chat, a "Send a test" button).
6. **Admin**: Admin → Team alerts gets the personal connect button and a Telegram column per
   staff member, role defaults, and the new oversight events. A Telegram log page (like the SMS log).
7. **Dhivehi**: messages follow the shop's or staff member's language, with `dv.json` entries.
8. **Tests**: connect and disconnect, code expiry and reuse, the webhook secret, each shop event
   reaching only the right shop and roles, owner-only events, blocked bots, the daily summary,
   and that email still goes as before.
9. **Docs**: `PRODUCTION_DEPLOY.md` (switching it on), the Seller Centre help page for shops,
   the privacy policy line.

## Switching it on (the owner, once)

1. In Telegram, message **@BotFather**, `/newbot`, choose a name and a username (for example
   `iruali_bot`). Copy the token it gives.
2. Admin → **Telegram** → The iruali bot: paste the token and save (as on Bake & Grill's
   Admin → Telegram: kept encrypted, never shown again). No cPanel needed.
3. Seller Centre → Settings → Telegram → **Connect my Telegram**, then tell shops about the button.

Only iruali.mv gets a bot. test.iruali.mv stays without one, or gets its own second bot (a bot can serve
one site only). Saving a token another site already uses is refused unless "Move it here" is ticked, and a
bot taken by another site is shown in red on Admin → Telegram and in the admin inbox.

## Keeping it working (compared with Bake & Grill, December 2026)

- **Tried again.** A message Telegram refuses for now (429 "too many requests", its own 5xx, a timeout) is
  logged as "will try again" and sent again by `RetryTelegramMessage`, waiting Telegram's `retry_after` or
  15 s, 30 s, 60 s… up to 5 tries. Only the Telegram message is retried, never the email or SMS with it.
- **No token in logs.** `Telegram::redact()` takes the bot token out of every error kept or shown.
- **Groups.** A group that becomes a supergroup is followed from the incoming message or from a send that
  says so (`migrate_to_chat_id`). Only the group's Telegram admins, or the shop's owner or a manager connected
  in their own chat, can `/stop` a shop's group.
- **Team group.** Sent through `TelegramSender::deliverToTeamGroup()` like every chat: logged, silent at night
  unless urgent (`telegram.team_urgent`), tried again, and a gone group is shown on Team alerts and in the inbox.
- **Instant delivery.** The site moves to checking every minute only when Telegram's calls fail on two looks
  20 minutes apart (a deploy's minute offline never counts), and tries instant again every 30 minutes.
- **New bot.** Saving a different bot switches off the chats connected to the old one quietly (no emails) and
  says how many must connect again; the team group must add the new bot.
- **Long messages** are cut in the middle so the link on the last line stays. Updates that fail are read again
  (three tries), and a chat gets 20 answers a minute at most.
- **Buttons for the team** (`App\Services\Telegram\TeamActions`) under team alerts, in a staff member's own
  chat or the team group: **Approve** a new product; **Approve** a shop's edit or **Do not approve…** with a
  reason to pick (the shop is emailed it); **Approve the shop** or **Decline…**; **Mark paid…** for a bank
  slip. Whoever presses must have connected their own Telegram (Admin → My alerts) and be allowed the same
  page on the website (config/staff.php), checked on every press; declining and money ask "Yes?" first, and
  Cancel puts the buttons back. Audited as that person, from Telegram. The website and the buttons share the
  same code (`ShopApprovalService`, `ProductReviewService`, `ManualPaymentService::confirm`).
- **Shops**: after "Start preparing", the button becomes **Mark as sent**.
- **Order cards** (`TelegramCards`): a shop's "New order" message is a card for its part of the order. When the
  part moves on (from Telegram or the website), every copy (owner, group, staff) is edited: "Now: being
  prepared." with **Mark as sent**, "Now: sent.", "Now: CANCELLED. Do not send it." (cards older than 14 days
  are left alone). The log keeps each message's `message_id` and `card` ("part:123").
- **SMS backup**: an urgent team alert (`telegram.team_urgent`) Telegram could not deliver is texted to whoever
  it missed (admins for the team group), once, and never to someone already texted about that event.
- **Old buttons are safe** (review, December 2026): Approve works only for a product never approved before
  and a shop that is approved and not suspended; Approve/Decline a shop only while its application waits;
  Mark paid only for the part of the payment the slip was for, and never for a transfer with no slip. Cards
  are edited only in chats still connected. After a fallback the site waits 30 minutes, then 1 hour, 2 hours…
  before trying instant delivery again.
- **Maximum use, part A (December 2026)**: `TeamDecisions` adds buttons for returns (approve with the website's
  suggested refund, or reject with a reason; the refund is still sent by a second person on the website),
  business documents (tied to the documents the message was about), a shop's bank account, campaign products,
  pre-orders waiting for a yes, item requests (decline), social post drafts, a review to hide, a person to stop
  from messaging, a locked staff account, a shop to suspend, and **Do not approve…** for a new product (new on
  the website too: `products.rejected_at`, the shop is told and sends it again by saving). New team alerts:
  `shop_documents`, `bank_changed`, `campaign_join`. `/waiting` in a staff member's own chat is the admin inbox
  with a message and buttons for each thing they may decide. A shop's edit sends one message (it sent two), a
  changed edit a new one, and bulk changes five then a single line.
- **Part B, asking the bot** (`TeamTools`, a staff member's own chat only, each for those who may open the same
  page): `/order ORD-AB12` (or its last characters), `/customer 7771234` (phone, email or name), `/shop name`,
  `/week`, `/month`, `/late`, `/lowstock`, and `/tell shops …` or `/tell Shop Name …` (a note "From iruali" to
  the shops' Telegram; says how many it reached; audited).
- **Part C, answering by replying** (`TelegramReplies`): Telegram's own Reply to a "new message" alert sends the
  words as iruali support (team) or as the shop (owner, or staff with Messages); a reply to a product question
  publishes the answer. Messages carry the customer's words and a `card` ("conv:12", "q:5") in the log; shops'
  answers have phone numbers and links hidden as on the website. Shops are now told of new product questions
  on Telegram (`NewProductQuestion`).
- **Part D, shop tools** (`ShopTools`): `/stock` (the lowest eight, or `/stock mug`; reply to a product's message
  with the new number, or press **Sold out**; the stock page's own rules apply), `/holiday on|off` (owner),
  `/preorders` (confirm or decline the ones waiting, after a Yes), **Ready for pickup** after Start preparing on
  a pickup order, the tracking number or boat as a reply after **Mark as sent**, `/mine` (the same as /orders),
  and a product photo sent to the bot in one's own chat, which starts a listing helper draft for the shop
  (an album is one product; the same limits as the website, `ListingGate`; the owner must have agreed to its
  cost on the website first).
- **Part E, customers** (`CustomerTools`): `/myorders` (their latest five) and `/track ORD-AB12` (shop by shop,
  with tracking and the expected date), only ever their own orders; five stars under the "delivered" message
  rate the order once (`OrderFeedback::rate()`, shared with the feedback page; 1 or 2 reaches the team); and a
  third customer event, `wishlist`: price drops (`WishlistPriceDrop`) and "back in stock" for a product they
  asked about. The bot's command menu (`Telegram::COMMANDS`) is set when the token is saved and refreshed nightly.
- `php artisan telegram:check` (add `--send-test` to message the team group) shows the bot, delivery, the
  team group, connected chats and the last day's sending.

## Customers (built in step 1a)

My Account → Notifications has a **Connect Telegram** button (shown once the bot is set up). A
connected customer gets their order and delivery updates on Telegram as well as by the email or
SMS they chose: order received and paid, status changes, a shop's part sent or cancelled, refunds.
The words are the SMS wording (Admin → SMS → Messages) with a link to the order. Pickup codes and
sign-in codes are never sent to Telegram.

## Viber and WhatsApp (not built)

Most customers use Viber and WhatsApp, which today are share buttons on product pages only.
Sending order updates through them is a paid service: WhatsApp Business charges per message
through Meta or a provider, and needs a verified business and approved message templates; Viber
Business Messages are sold through partners with a monthly minimum. Worth doing once order volume
justifies the cost. SMS already reaches every customer in the meantime.

## Decisions (owner)

- [x] Customer details in shop messages: the island only; no name, phone or address (built).
- [x] Daily summary for management: yes, at 21:00 (step 1b).
- [x] "Shop cancels often": 3 cancellations in 7 days (step 1b).
- [x] Phase 1a first (built), 1b after it, buttons (Phase 2) later.
- [x] No bot for test.iruali.mv (2026-11-30).
- [x] A manager role for iruali's team (2026-11-30); what it may open is listed above: confirm or change.
- [x] Shops use Telegram for their business (owner, 2026-11-30).
