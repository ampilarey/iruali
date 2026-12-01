# Production deploy (iruali.mv)

Production is **never** deployed automatically. `test.iruali.mv` deploys itself on every
merge to `main` (see `TEST_AUTO_DEPLOY.md`); production is deployed **by hand** with one
command in cPanel → Terminal, and rolled back with one command.

**For now production follows `main`** (no release tags needed): once a change is on
test.iruali.mv and looks right, run on the server

```bash
bash ~/deploy-live.sh
```

`~/deploy-live.sh` (made once, below) fetches the newest deploy scripts from `main` and runs
`scripts/deploy-production.sh main ~/iruali ~/public_html`: the newest commit on `main`, the
one test.iruali.mv runs, refused while GitHub's checks for it are failing or still running.
Everything else is as for a tag: maintenance page, composer, migrations, caches, docroot sync,
health check and smoke test, automatic rollback on failure, a line in `deploys.log`.

Make `~/deploy-live.sh` once:

```bash
cat > ~/deploy-live.sh <<'SH'
#!/bin/bash
# Deploy the newest main to iruali.mv (docs/PRODUCTION_DEPLOY.md)
set -e
cd ~/iruali
git fetch -q origin main
mkdir -p ~/deploy-tools
for f in deploy-production.sh deploy-lib.sh rollback-production.sh; do git show origin/main:scripts/$f > ~/deploy-tools/$f; done
bash ~/deploy-tools/deploy-production.sh main ~/iruali ~/public_html
SH
```

The deploy confirms the new code is live by reading the commit from `/api/health`. If the
site keeps that private (`HEALTH_DETAIL_TOKEN` set), the script sends the same token from `.env`
as `X-Health-Token`; with no token it checks that the site answers healthy, warns, and relies on
the smoke test.

Release tags (below) still work and can come back later: `deploy-production.sh <tag>` or
`--latest-tag`.

```
main ──push──▶ GitHub Tests ──▶ test.iruali.mv (automatic)
  │
  ├─ on the server, when ready: bash ~/deploy-live.sh                  (newest main)
  │
  └─ later, optionally: scripts/release.sh ──▶ tag vYYYY.MM.DD ──▶ GitHub "Release" workflow
                                  │
                                  └─ on the server: bash scripts/deploy-production.sh vYYYY.MM.DD
                         rollback either way: bash scripts/rollback-production.sh
```

Why no deploy from GitHub: the production server is cPanel shared hosting reached over SSH /
cPanel Terminal, and a release should go out when a person has looked at the test site, picked
a quiet moment, and is there to watch the health check and smoke test (which roll the release
back on failure).

## 1. Cut a release (on your machine)

```bash
git checkout main && git pull
bash scripts/release.sh            # tags today's date, e.g. v2026.10.01 (then .2, .3 … the same day)
bash scripts/release.sh v2026.10.05 -m "Island delivery fees"   # or name it yourself
```

The script refuses unless you are on `main`, the tree is clean and `main == origin/main`.
With `GITHUB_TOKEN` (or `GH_TOKEN`) in the environment it also asks the GitHub API whether
every check run for that commit is green and stops if not; without a token it tags anyway
and says so. It creates an **annotated** tag and pushes it. The push starts
`.github/workflows/release.yml`, which runs Pint + the full test suite on the tagged commit
and publishes a GitHub Release with generated notes. If that workflow is red, do not deploy
the tag.

## 2. Deploy the tag (on the server)

In cPanel → Terminal (or SSH), in the production checkout:

```bash
cd <app root>
git fetch --tags origin && git checkout origin/main -- scripts/     # the first time only: get the current scripts
bash scripts/deploy-production.sh v2026.10.01 [<app root>] [<docroot>]
bash scripts/deploy-production.sh --latest-tag                         # or: the newest v* tag
```

- `<app root>`: the Laravel checkout (folder with `artisan` and `.env`). Defaults to the folder
  the script lives in; `DEPLOY_ROOT` in the environment works too.
- `<docroot>`: only if the domain's document root is a **separate folder** from
  `<app root>/public` (as on test.iruali.mv). Built CSS/JS, images, favicon, manifest,
  `.htaccess` and a front-controller `index.php` pointing at the app root are synced there.
  Leave it off when the domain already points at `<app root>/public` (`DEPLOY_DOCROOT` works too).

What it does, in order:

1. Takes `main` (the newest commit on origin/main, refused while its GitHub checks are failing,
   running or not there yet) or a release tag; refuses any other branch or a bare commit, and
   refuses if the server checkout has local changes.
2. Appends a `status=started` line to `storage/app/deploys.log` (tag, new commit, previous
   commit and its tag, UTC time, who ran it).
3. `php artisan down`, `git fetch --tags`, **detached checkout of the tag**.
4. `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`.
5. `config:cache`, `route:cache`, `view:cache`, `event:cache`; `storage:link` if the link is
   missing; docroot sync when a docroot was given; deploy stamp; `queue:restart`.
6. `php artisan up`, then `GET APP_URL/api/health` must answer `healthy` with the new commit,
   then `php artisan iruali:smoke` must pass (home, product, category, search, cart, login,
   `/up`, health, sitemap, robots — and, when `SMOKE_USER_EMAIL` is set in `.env`, a real order
   placed, taken to BML's pay page, cancelled and its stock checked back).
7. Appends `status=ok`.

**On any failure** after the checkout it rolls back by itself: checkout of the previous commit,
`composer install`, caches, docroot sync, `up`, a `status=rolled-back` line, exit code 1.
Database migrations are **not** reversed (they only add columns and tables in this project;
check `php artisan migrate:status` if the failed release carried one).

`https://iruali.mv/api/health` then shows `"tag": "v2026.10.01"` and the commit.

## 3. Roll back (on the server)

```bash
bash scripts/rollback-production.sh                 # back to what ran before the last successful deploy
bash scripts/rollback-production.sh v2026.09.30     # or to a named tag / commit
```

It prints a warning that migrations are not reversed and lists the migration commits between
the two versions, then does the same steps as a deploy without `migrate`, ends with the health
check and smoke test, and appends a `rollback … status=ok` line to `deploys.log`. If a migration
must go, reverse it by hand first (`php artisan migrate:rollback --step=1` on the *new* code,
then roll back the code).

`storage/app/deploys.log` is the history: one line per attempt, `deploy` or `rollback`, with
`status=started|ok|rolled-back|failed`.

## 4. First deploy, step by step

One-off, in cPanel → Terminal, as the cPanel user:

1. **Clone** next to the test site: `cd ~ && git clone https://github.com/ampilarey/iruali.git iruali`
   (`<app root>` is `/home/iruali/iruali`). Point the domain's document root at
   `<app root>/public` in cPanel → Domains; if cPanel insists on its own docroot folder, keep
   that folder and pass it as `<docroot>` to every deploy.
2. **Runtime folders**: `mkdir -p storage/framework/{cache/data,sessions,views} storage/logs storage/app/public storage/app/private bootstrap/cache`.
3. **`.env`**: `cp .env.example .env`, then set `APP_ENV=production`, `APP_DEBUG=false`,
   `APP_URL=https://iruali.mv`, the MySQL `DB_*` values (database and user made in cPanel →
   MySQL Databases), `SESSION_DRIVER=database`, `CACHE_STORE=database`,
   `QUEUE_CONNECTION=database`, the mail settings, `ALERTS_EMAIL`, and the BML keys from
   `PAYMENTS_BML.md`. Then `php artisan key:generate`.
4. **Smoke customer** (recommended): set `SMOKE_USER_EMAIL=smoke@iruali.mv` and a long
   `SMOKE_USER_PASSWORD`, then after the first deploy run `php artisan iruali:smoke --setup`.
   The account is flagged `is_smoke_test` and never gets emails, points or counted in analytics.
5. **Deploy the first tag**: `bash scripts/deploy-production.sh --latest-tag`. The first run
   migrates the empty database, caches, links storage and runs the checks; the health check
   needs the domain to already resolve to this checkout.
6. **Admin account**: never run `db:seed` on production. Run `php artisan staff:create you@example.com`
   (it asks for the password, which is never typed into the command line or `.env`), sign in, and turn
   on two-step sign-in from My Account → Security.
7. **Scheduler cron** (cPanel → Cron Jobs, every minute):
   `cd /home/iruali/iruali && php artisan schedule:run >> /dev/null 2>&1`
8. **Check**: `php artisan iruali:ready` must end with `READY`; `php artisan iruali:smoke --place-order`
   must end with `SMOKE OK`; open `https://iruali.mv/api/health`.

Every later release: `bash ~/deploy-live.sh` (newest `main`, see the top of this page). With tags, step 2 above: `bash scripts/deploy-production.sh <tag>`.

## After deploying

- `https://iruali.mv/api/health` shows `"tag"` and `"commit"` of the running release.
- Demo data (`MarketplaceDemoSeeder`) is for test only. Don't seed it on production.
- Before launch, take the demo shops and sample products off test.iruali.mv from
  **Admin → Settings → Sample data** (or `php artisan demo:remove --force` on the server);
  **Restore sample data** (`php artisan demo:restore --force`) puts them back. While nothing is
  on sale, the post-deploy smoke test skips the product page and the test order (it does not
  fail, so a deploy is not rolled back for an empty shop); it tests ordering again as soon as a
  real product is on sale with stock. It still fails if products are on sale but the sitemap or
  product pages do not show them.
- `php artisan iruali:smoke --place-order` can be run at any time; it leaves one cancelled
  order per run under the smoke customer.

## GST (tax): before you switch it on

iruali is **GST-ready** but ships with nothing switched on: iruali is "not GST-registered", no shop
is registered, and checkout, prices and receipts look exactly as before. Before launch or before
registering:

1. **Confirm with your accountant or MIRA** that 8 % is the right rate for what is sold on iruali,
   what your tax invoices must show, and how commission and delivery fees should be treated. This
   software does not decide any of that for you.
2. Fill in **Admin → Settings → Business details** (registered name, address): they print on
   iruali's receipts and commission invoices.
3. Once registered, open **Admin → Tax** (`/admin/tax`), choose "Yes, GST-registered", enter the
   TIN from the MIRA certificate (format `1012345GST501`), check the rate and the invoice number
   prefix, and save. It applies to orders placed from then on; earlier orders keep the GST they
   were placed with. Every change is in the audit log.
4. Ask GST-registered shops to fill in **Seller Centre → Settings → Tax**; their paid orders then
   get tax invoices instead of receipts.
5. Each month, **Admin → Tax → Monthly GST report** (CSV download) has the figures for your
   accountant. Finance staff can open the tax pages too (`config/staff.php`).

Commission is treated as including GST (shops' earnings do not change when iruali registers); if
your accountant wants GST added on top of commission instead, that is a change to the commission
rules, not a setting.

## What must keep running on the server

- **Scheduler cron** (set up in the first-deploy steps; unpaid-order cleanup, nightly database
  backups, queued mail, token pruning): check with `php artisan schedule:list`. Backups go to
  the disk set in `config/backup.php`; run `php artisan backup:run --only-db` once by hand and
  keep copies off the server.
- **Demo accounts:** on any non-local server the migration `rotate_demo_account_passwords` gives every `*@example.com` shop a random password. `admin@example.com` is left alone so you are not locked out: change its password from My Account, or delete it once a real admin exists.
- **Uploads:** product photos live in `storage/app/public` and the app serves them at `/storage/...` (the host's web server does not follow a link out of the docroot). The deploy scripts remove any `<docroot>/storage` link or empty folder, which would hide that route.
- **Runtime folders** on a fresh clone: `mkdir -p storage/framework/{cache/data,sessions,views} storage/logs storage/app/public storage/app/private bootstrap/cache`.
- **Timezone** is `Indian/Maldives` by default (`APP_TIMEZONE`).

## Is it ready to run unattended? `php artisan iruali:ready`

Run it after every deploy and whenever something feels off. It prints one row per check
(scheduler heartbeat, cache, sessions, queue worker, mail, BML Connect, last backup,
uploads, APP_* settings, timezone, error alerts) with PASS / WARN / FAIL and a one-line fix,
ends with `READY` or `NOT READY (n failures)` and exits 1 on failure, so it can go in a
deploy script.

- `--offline` skips the network call to the BML API.
- `--send-test-mail=you@iruali.mv` also sends a real email through the configured mailer.

The admin dashboard shows the same checks (offline, refreshed every 5 minutes) in the
**System status** panel, so a red row is visible without a terminal. The scheduler check
works from a heartbeat the cron writes every minute; if it says the scheduler has not run,
nothing scheduled (backups, queued mail, unpaid-order cleanup) is running either.

## Text messages (SMS) through Dhiraagu

Until an SMS gateway is set, texts (verification codes, order updates) are only written to
**Admin → SMS** (`SMS_DRIVER=log`). iruali calls Dhiraagu's messaging API the same way Akuru
does (`SmsGatewayService::sendViaDhiraagu` there): a POST to
`https://messaging.dhiraagu.com.mv/v1/api/sms` with the number as `9607771234`, the text, and
`authorizationKey` = base64 of the Dhiraagu Bulk SMS `username:password`
(`printf '%s' 'username:password' | base64`); a reply with `"transactionStatus": "true"` means
sent.

The simple way, in `.env` (the driver builds the key itself):

```
SMS_DRIVER=dhiraagu
SMS_DHIRAAGU_USERNAME=the-portal-username
SMS_DHIRAAGU_PASSWORD=the-portal-password
```

Add `SMS_DHIRAAGU_SENDER=true` with `SMS_SENDER_ID=iruali` only once Dhiraagu has approved the
sender name. Or, through the generic HTTP driver, with `KEY` replaced:

```
SMS_DRIVER=http
SMS_URL=https://messaging.dhiraagu.com.mv/v1/api/sms
SMS_METHOD=POST
SMS_BODY_TEMPLATE='{"destination":["{to_plain}"],"content":"{message}","authorizationKey":"KEY"}'
SMS_SUCCESS_REGEX='"transactionStatus"\s*:\s*"true"'
```

Texts then go out under the account's default sender name. To show another name (e.g.
`iruali`), have Dhiraagu approve it, set `SMS_SENDER_ID=iruali` and add `"source":"{sender}"`
to the template. `{to_plain}` is the number as Dhiraagu wants it; `{to}` keeps the plus and
`{to_local}` is the seven digits. Then `php artisan config:cache` and
`php artisan sms:test 7771234` (or Admin → SMS → test send), which prints Dhiraagu's reply:
`transactionDescription` says why a text was refused; HTTP 401 means the key is wrong.

## Team alerts (Telegram and SMS)

**Admin → Team alerts** sends a short message when something needs a person: new order, bank
slip to check, refund due, dispute, return, shop application, product to review, payment error,
failed backup, SMS limit reached. Each staff member ticks what they want by SMS (to the phone on
their account); the events ticked for the Telegram group are posted there. The contact email keeps
getting its emails as before.

Telegram: message **@BotFather**, `/newbot`, save the token on Admin → Telegram, add the bot to the team group, send any
message in the group, then Admin → Team alerts → **Find my group** → save → **Send a test**.

### Telegram for shops and customers

The same bot also sends each shop its own notifications and customers their order updates
(`TELEGRAM_PLAN.md`). Once the token is set (iruali.mv only):

- Shops: Seller Centre → Settings → **Telegram** → Connect my Telegram / Add to a group. Staff
  (manager, packer) connect their own chat from the same page.
- Customers: My Account → Notifications → **Connect Telegram**.
- Admin → **Telegram**: which shops are connected, the last message to each, and the log (90 days).
- iruali's staff: Admin → **My alerts** → Connect my Telegram. Each role gets its own team alerts
  (`config/telegram.php` `team_events`): finance the money ones, support complaints, disputes, returns
  and messages, catalogue products and shop applications, a manager all of those plus the shop
  oversight alerts and the evening summary, an admin everything.
- `iruali:oversight` (09:00): shops with 3 or more paid orders cancelled in 7 days, and products that
  sold 5 or more units in 30 days and are out of stock. `iruali:oversight --summary` (21:00): the day's
  paid orders, sales, cancellations, returns and disputes, with each shop's share.

Switching it on: message **@BotFather**, `/newbot`, then paste the token it gives on
**Admin → Telegram → The iruali bot** and save. The site checks it with Telegram, keeps it encrypted
(with `APP_KEY`), never shows it again and leaves it out of the audit log; a staging copy made with
`iruali:anonymise` has it blanked. (`TELEGRAM_BOT_TOKEN` in `.env` still works when nothing is saved
in Admin.) Saving the token switches on **instant delivery**: Telegram calls
`/api/telegram/webhook` (checked with a secret) for messages and button presses. If its calls stop
arriving the site goes back to asking every minute (`telegram:poll`, from the scheduler) by itself;
Admin → Telegram shows which is in use and can switch it. Shops get a **Start preparing** button
under new orders and the commands `/orders`, `/today`, `/help`.

## Travel eSIMs (eSIM Access)

`ESIM_PLAN.md` has the whole plan. Set up so far, in **Admin → eSIM** (admins only):

- **Connection:** paste the AccessCode and SecretKey from the eSIM Access console (Developer). They are
  checked by asking for the balance, kept encrypted, and never shown again.
- **Prices:** MVR for one US dollar, the margin (one for everything, or `IN 30` lines for single
  destinations), rounding, and the destinations shown first.
- **Plans:** read from eSIM Access every 6 hours (`esim:sync`) and with "Refresh plans"; each shows its
  cost, price and profit and can be switched off.
- **Selling:** off until "Sell eSIMs to customers" is ticked, which needs the keys and iruali's own shop
  (Admin → Settings → Payments). While it is off, an admin can open `/esim` and make a real test purchase.
- **A sale:** the customer picks a plan at `/esim/<country>`, pays by card (BML), and the eSIM is bought
  from eSIM Access at once (`EsimProvisioner`: the order page, a queued job and `esim:provision` every
  minute all push it along; the same reference is sent each time, so it is never bought twice). The QR
  code shows on the order page and a link is emailed. If it cannot be issued within 30 minutes (no
  balance, the plan gone, its cost above what was paid), the order is cancelled, the refund is raised
  (Admin → Orders, sent in BML's portal as usual) and the team is alerted.
- **After the sale:** My Account → My eSIMs shows data left and when it ends; reminders go out at 100 MB
  and at one day left; the customer can top up, and can cancel an eSIM never installed for a refund.
  Admin → Travel eSIMs lists the eSIMs sold, with "Check" and "Cancel and refund", and has the button
  that switches on eSIM Access's notifications (it sets the address in your eSIM Access account).
- **Keep the eSIM Access balance topped up:** with no balance nothing can be issued and every sale
  ends as a refund.

## Staff roles, 2FA and the audit log

- Roles: **admin** (everything), **manager** (oversees every shop: all that support, finance and
  catalogue may open together, plus the shops and the Telegram log; not settings, staff roles, legal
  pages or the bot's token), **support** (dashboard, inbox, orders, returns, moderation,
  disputes, messages, SMS, users read-only), **finance** (dashboard, inbox, payouts, refunds,
  analytics, errors read-only, audit log, rewards, gift cards) and **catalogue** (dashboard,
  inbox, brand pages, product approvals, campaigns). Refunding to a customer's wallet stays
  with admins. What each may open is the route list in `config/staff.php`; the
  `StaffAccess` middleware on the admin group enforces it and the admin nav hides the rest.
  Admins give someone support, finance or catalogue from **Admin → Users**; shop owners and
  shop staff cannot be given a staff role (use a separate account).
- Every staff member must have **two-step sign-in** on (`STAFF_REQUIRE_2FA`, default true);
  without it, `/admin` redirects to My Account → Security. Admins can make it optional in
  **Admin → Settings → "Staff must use two-step sign-in"** (audited); staff who already use it
  are still asked for the code until they turn it off in My Account → Security (refused while it is
  required, so nobody locks themselves out). From the server: `php artisan staff:two-factor off|on`. Set
  `STAFF_REQUIRE_2FA=false` only on a development machine.
- **Audit log** at **Admin → Audit log** (`/admin/audit`, admin + finance): order status
  changes and cancellations, refunds flagged/recorded, payouts, seller approve/reject/suspend,
  product approvals, settings and legal pages saved, vouchers, role changes and staff
  sign-ins, with who, when, IP and the changes. Code records one with
  `Audit::record('action', $model, [...])`.

## Refreshing the staging site

`test.iruali.mv` should run on a recent copy of the production database **with the
personal data replaced**. `php artisan iruali:anonymise --force` gives every non-staff user
a made-up Maldivian name, `user<id>@example.test`, phone `7000000+id`, a random password,
and clears their tokens, 2FA secrets, sessions, social sign-ins and push subscriptions. It also
rewrites or empties saved addresses, shop bank accounts, the texts sent (number and wording),
messages and guest conversations, complaints and staff notes, order addresses, guest and gift
details, business buyer details, gift cards, return, dispute, feedback and request notes, the email
lists (newsletter, stock alerts, waiting lists, invitations) and OTPs. The full list is
`AnonymiseCommand::COVERED`; `AnonymiseTest` fails when a new column that looks personal is
neither covered nor explained. Staff accounts (every role in `config/staff.php`) are kept so the
team can sign in. Uploaded files (`storage/app`) are not copied to staging.
Without `--force` it only prints the counts; on an `APP_ENV=production` install it refuses
unless `--i-know-this-is-production` is given.

1. On production: `cd <prod app> && php artisan backup:run --only-db` (or
   `mysqldump -u <user> -p <prod_db> | gzip > /home/iruali/prod.sql.gz`).
2. On staging: `gunzip < /home/iruali/prod.sql.gz | mysql -u <user> -p <test_db>`
3. `cd <test app> && php artisan migrate --force && php artisan iruali:anonymise --force`
4. `php artisan iruali:ready --offline` to confirm the copy works.

Weekly cron on the server (Sunday 03:30, after the nightly backup), with both apps on the
same host:

```
30 3 * * 0 cd /home/iruali/iruali && mysqldump -u iruali -p"$DB_PASS" iruali_prod | mysql -u iruali -p"$DB_PASS" iruali_test && cd /home/iruali/test && php artisan migrate --force && php artisan iruali:anonymise --force >> storage/logs/anonymise.log 2>&1
```

Never run the anonymiser against the production database, and never copy a production
database anywhere without running it.

## Admin inbox

**Admin → Inbox** (`/admin/inbox`, badge in the admin nav) lists what is waiting for a
person: shops awaiting approval, products pending review, refunds due, open returns, BML
payments that failed in the last 24 h, best sellers almost out of stock, unresolved errors.
Each row opens the page that deals with it; support and finance see only the rows they can
open. New features add a row with `AdminInbox::register('key', fn () => [...])` from a
service provider (see `app/Support/AdminInbox.php`).

## Backups: off the server, and tested

- Nightly `backup:run --only-db` (02:00) writes to every disk in `BACKUP_DISKS`
  (comma list; default `local` = `storage/app/private`). Set `BACKUP_DISKS=local,s3` and the
  `AWS_*` keys in `.env` to also keep a copy off-site. The `s3` disk works with AWS S3,
  **Backblaze B2** (`AWS_ENDPOINT=https://s3.<region>.backblazeb2.com`) and **MinIO**
  (`AWS_USE_PATH_STYLE_ENDPOINT=true`). Backup failures are mailed to `ALERTS_EMAIL`.
- `php artisan iruali:ready` fails when the newest backup on the first disk is older than 48 h.
- **Restore drill**, 1st of every month at 04:00 (`php artisan backup:restore-drill`): the
  newest backup is downloaded, unzipped, its SQL dump restored into `DB_DRILL_DATABASE`
  (never the live database; created if missing), the orders/users/products row counts are
  compared with the live database, the drill tables are dropped and a pass/fail report is
  mailed to `ALERTS_EMAIL`. Set `DB_DRILL_DATABASE=iruali_drill` in `.env` and give the DB
  user `CREATE` on it (in cPanel: create the database and assign the same user).
  Run it by hand after changing anything about backups.

## Error alerts (no external service needed)

Every reported exception is counted in the `error_events` table, one row per place in the
code (class + file + line), and listed at **Admin → Errors** (`/admin/errors`) with a
"Mark resolved" button; a resolved error reopens by itself if it happens again. 404s,
419s, validation and sign-in errors are not tracked.

- **Payment errors** (anything thrown from `BmlConnect`, `PaymentService` or the payment
  controller) email `ALERTS_EMAIL` immediately, at most once an hour per error. With no
  `ALERTS_EMAIL`, the contact email from Admin → Settings is used.
- **Daily digest** at 07:00 Maldives time (`php artisan errors:digest`): new errors from the
  last 24 hours and the ten most frequent, sent only when there is something to report.
- **Sentry (optional):** `composer require sentry/sentry-laravel` and set
  `SENTRY_LARAVEL_DSN` in `.env`. Sentry then does the alerting; the local table and admin
  page keep working, only the immediate payment alert email is left to Sentry.

**Queued mail:** every notification is queued. The scheduler starts a short
`queue:work --stop-when-empty` every minute, so with `QUEUE_CONNECTION=database` no
separate worker process is needed. Failed jobs are kept 7 days (`queue:prune-failed`) and
show up as `php artisan queue:failed`; `php artisan queue:retry all` resends them.
