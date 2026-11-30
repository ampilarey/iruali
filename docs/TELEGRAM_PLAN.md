# Telegram for shops and for iruali's team: plan

Status: **plan, waiting for the owner's go-ahead** (written 2026-11-30). Nothing here is built yet.

## Why

Most shops and staff live on their phones. Email gets missed, and SMS costs money for each message.
Telegram is free, instant and already used in the Maldives. The plan has two parts:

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
- A shop can also connect a **Telegram group** (for example the shop owner and the packers):
  add the bot to the group, then send the code shown in the Seller Centre in the group.
- To disconnect: a button on the site, or `/stop` to the bot, or remove the bot from the group.
  A staff member removed from a shop, or from iruali's team, is disconnected automatically.
  If someone blocks the bot, that connection is switched off by itself.

### Shops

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
| Admin / manager | Everything |
| Finance | New orders, bank slips to check, payment errors, refunds due, payouts due, GST return due, pre-order balances overdue |
| Support | Complaints and low ratings, disputes, returns, messages to iruali, reported messages, late orders |
| Catalogue | Products to review, new shop applications, item requests |

Plus the current site alerts (site problem, backup failed, SMS limit, staff account locked) for admins.

New events for overseeing the shops:

| Event | When |
|---|---|
| Shop slow to accept | A paid order not started by its shop within the set hours (today it only tells the shop) |
| Shop cancels often | A shop cancels 3 or more orders in 7 days |
| Popular product out of stock | A product with sales in the last 30 days hits zero stock |
| Daily summary (optional) | At a set time: orders, sales, cancellations, returns and open problems, per shop, for the day |

### Privacy and safety

- Messages carry the minimum (order number, amount, island, first name); everything else stays on
  the site behind sign-in.
- The privacy policy gets a line that shops and staff can choose Telegram notifications, and that
  these go through Telegram's servers.
- The bot only talks to people who connected with a valid code. It ignores everyone else.
- Telegram is told our webhook address with a secret; any call without the secret is refused.
- A shop staff member gets only what their shop role allows. A shop never gets another shop's data.
- Everything that is sent is logged (who, what, when, delivered or failed), visible to admins, and
  pruned after 90 days like the SMS log.
- Telegram limits a bot to about 30 messages a second; the sending queue keeps under that.

## Phases

**Phase 1 (this plan): notifications only.** Everything above.

**Phase 2 (later, after Phase 1 has run for a while): buttons inside Telegram.** For example
**Start preparing** under a shop's new order, **Approve / Reject** under a product to review, or
**Mark payment received** for a bank slip. Each button needs the same permission checks as the
website, so it gets its own plan and security review.

## Building it (technical)

1. **Connections table** `telegram_links`: `chat_id`, `chat_type` (private/group), `chat_title`,
   `user_id` (who connected), `shop_id` (null for iruali staff), `scope` (owner, group, staff,
   team), `events` (json), `active`, `blocked_at`, timestamps. A table for the one-time
   connect codes (hashed, 15 minutes).
2. **Webhook** `POST /api/telegram/webhook` with Telegram's `secret_token` header checked, named
   throttle. Handles `/start <code>`, a code sent in a group, `/stop`, the bot being removed from a
   group, and "blocked by the user" errors. `php artisan telegram:webhook` sets the webhook URL
   (run once per site, by the deploy script if the token is set). "Find my group" moves to this too.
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

## Switching it on (the owner, once, at the end)

1. In Telegram, message **@BotFather**, `/newbot`, choose a name and a username (for example
   `iruali_bot`). Copy the token it gives.
2. In cPanel → Terminal, put the token in `.env` with a `read -s` prompt (the exact commands will be
   in `PRODUCTION_DEPLOY.md`; never paste the token into a command or a chat), then
   `php artisan telegram:webhook`.
3. Admin → Team alerts → **Connect Telegram** for yourself, then tell shops about the new button.

The bot used today for team alerts can be the same bot, so nothing already set up is lost.

## Decisions (owner)

- [ ] Customer details in shop messages: first name and island only (recommended), or full details.
- [ ] Daily summary for management: yes or no, and at what time.
- [ ] "Shop cancels often": 3 cancellations in 7 days, or another number.
- [ ] Start Phase 1 now, with buttons (Phase 2) later.
