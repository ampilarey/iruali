# Servers: how iruali is actually set up and deployed

Read this before touching deploys, `.env` or the server. It describes the real setup as of
October 2026; `PRODUCTION_DEPLOY.md` and `TEST_AUTO_DEPLOY.md` have the background.

## The two sites

Both run on one cPanel account (`iruali@sg-s2`, Singapore), reached through cPanel → Terminal.

| | test.iruali.mv | iruali.mv (production) |
| --- | --- | --- |
| App folder | `/home/iruali/test` | `/home/iruali/iruali` |
| Web root (docroot) | `/home/iruali/home/iruali/test.iruali.mv` | `/home/iruali/public_html` |
| Database | its own (see its `.env`) | `iruali_prod` (user `iruali_iruali`) |
| Updates | **automatically** on every merge to `main` that passes CI | **by hand**: `bash ~/deploy-live.sh` |
| Data | demo shops and products (Admin → Sample data) | real data only, never demo seeders |

The old pre-launch database `iruali_iruali` is kept as a backup and is not used.

## Deploying production

```bash
bash ~/deploy-live.sh
```

That is the whole routine. `~/deploy-live.sh` (made once, content in `PRODUCTION_DEPLOY.md`) fetches
`main`, copies the newest `scripts/deploy-*.sh` to `~/deploy-tools/`, and runs
`deploy-production.sh main ~/iruali ~/public_html`:

- refuses while GitHub's checks for the newest `main` commit are failing or still running
  (wait ~5 minutes after a merge);
- maintenance page (the deploy stops if it can't be shown) → checkout → `composer install --no-dev`
  → `config:clear` → database backup (the deploy stops if it fails) → `migrate --force` → caches →
  copies built assets and a front-controller `index.php` into `public_html` → `up`;
- `/api/health` must answer healthy (and, with `HEALTH_DETAIL_TOKEN` in `.env`, report the new
  commit), the home page's stylesheet must load, then `php artisan iruali:smoke` must pass;
- any failure rolls the code back by itself (back on the maintenance page while it does; migrations
  are not reversed), and so does the terminal closing or Ctrl-C half way;
- every run is a line in `~/iruali/storage/app/deploys.log`.

**When BML refuses the key** (switched off, regenerated, or meant for the other environment), the
smoke test's order lands on its own page with "Pay now" instead of BML's. The smoke test then asks BML
itself: on a plain 401 or 403 it marks "BML pay page loads" as SKIP, still cancels the test order and
checks the stock, prints `WARNING: BML refused the API key`, and the deploy goes through, because
rolling the code back cannot fix the bank's side. Customers cannot pay by card until the key in `.env`
is right (or card payment is switched off in Admin). BML down, slow or answering anything else still
fails the deploy and rolls it back.

On an unreliable connection run it inside `screen` (or `nohup bash ~/deploy-live.sh &`), so a
dropped terminal does not stop it. If a deploy did stop half way, running it again carries on from
the maintenance page.

Roll back by hand: `bash ~/deploy-tools/rollback-production.sh` (to the version before the last
deploy; after re-deploying the same commit, still the one before it).

**No release tags for now.** Production follows `main`. `deploy-production.sh <tag>` still works if
tags come back. Claude Code sessions cannot push tags; the owner would create them on GitHub.

## Production `.env` (values that matter; secrets live only on the server)

| Setting | Value |
| --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | `https://iruali.mv` |
| `DB_DATABASE` | `iruali_prod` |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | `database` |
| Mail | SMTP `mail.iruali.mv`, port 465, `MAIL_SCHEME=smtps`, user and sender `admin@iruali.mv` |
| `ALERTS_EMAIL` | `admin@iruali.mv` |
| `HEALTH_DETAIL_TOKEN` | random; lets the deploy check the commit in `/api/health` |
| SMS | Dhiraagu, same API and login as Akuru (`PRODUCTION_DEPLOY.md` → SMS); set with `smssetup` |
| BML | **not set yet**: card payment is off until the BML keys are added. Bank transfer and cash on delivery can be switched on meanwhile in Admin → Settings → Payment methods |
| Logs | `LOG_STACK=daily`, `LOG_LEVEL=warning` (or `error`), `LOG_DAILY_DAYS=14`. `iruali:ready` fails on the never-rotated `single` log in production, and warns on debug level or more than 200 MB of logs |
| `BACKUP_DISKS` | `local,s3` (or another off-server disk from `config/filesystems.php`, e.g. an S3-compatible bucket with the `AWS_*` settings). **Only `local` today**: `iruali:ready` fails until an off-server disk is added (owner decision C). Database nightly at 02:00, `storage/app` files weekly (Sunday 03:00); the deploy also takes a database copy before every migration |
| `SMS_DRIVER` | `dhiraagu`. `log` fails `iruali:ready` on production (texts would never leave the server) |

Admin: `admin@iruali.mv`, two-step sign-in required for all staff unless switched off in Admin → Settings ("Staff must use two-step sign-in"). Locked out of /admin by it: `php artisan staff:two-factor off` on the server (`on` puts it back).

Scheduler (crontab of `iruali`):
```
* * * * * cd /home/iruali/iruali && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
* * * * * /home/iruali/test/scripts/self-update-test.sh >> /home/iruali/self-update-test.log 2>&1
```

Health: `php artisan iruali:ready` (expects only BML, and backups until an off-server disk is set, to fail). For an uptime
monitor, `/api/health/ready` answers 200, or 503 when the database, cache or storage fails or the cron
(scheduler) has not run for 10 minutes
(`/api/health` is unchanged for the deploy check). `ops:watch` (every 10 minutes) alerts when queued
jobs fail or the queue worker stops.

Optional `.env` for social posting (Admin → Social posts): `FACEBOOK_PAGE_ID`, `FACEBOOK_PAGE_TOKEN`
(a long-lived page token) and `INSTAGRAM_ACCOUNT_ID`. Nothing posts without them and an approval.

Listing helper (Admin → Listing helper; `docs/AI_LISTING_PLAN.md`): nothing is needed in `.env`. The Claude
and Google Gemini keys are pasted into that page, checked before saving, kept encrypted in the database and
never shown again. It stays off until a key is saved and the switch is on. `ANTHROPIC_API_KEY` /
`GEMINI_API_KEY` in `.env` work only as a fallback. Drafts and their photos are cleared daily
(`ai:prune-listings`, 04:35) after 30 days; photos are read in the queue, so the queue worker must be running.

Staff from the server: `php artisan staff:list`, `staff:create email --role=…` (the password is typed
hidden, or left empty for "Forgot password"), `staff:unlock email` after too many wrong tries.

Copy live data to test: restore a production backup on test, then `php artisan iruali:anonymise`
there before anyone uses it (it replaces customers' names, emails, phones and addresses).

## Rules learned the hard way

- **Never run `db:seed` on production.** Reference data was loaded once with
  `PermissionSeeder RoleSeeder CategorySeeder IslandSeeder`; demo seeders never.
- **Edit `.env` with a helper, not by appending.** The file may lack a final newline, so a plain
  `echo KEY=value >> .env` glues onto the last line. Use (escapes `& | \`, adds the newline):
  ```bash
  setenv() { v=$(printf '%s' "$2" | sed 's/[&|\\]/\\&/g'); if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$v|" .env; else [ -n "$(tail -c1 .env)" ] && echo >> .env; printf '%s=%s\n' "$1" "$2" >> .env; fi; }
  ```
  then `php artisan config:cache`.
- **Commands that ask questions (`read`) must be wrapped in a function** and the function called
  by typing its name: in a pasted block, `read` swallows the next pasted line as its answer.
- **Never put passwords or keys in commands you hand out, or ask for them in chat.** Prompt with
  `read -s` on the server instead. Never leave placeholders like `CHOOSE-A-STRONG-PASSWORD` in a
  command that will be run as-is.
- `config:cache` is on: after changing `.env`, run `php artisan config:cache`. `env()` outside
  `config/` returns null then; values given on the command line (`KEY=x php artisan …`) still work.
- `bootstrap/app.php`'s middleware callback runs **before** `.env` is loaded on a web request: read
  settings through `config()` in a service provider, never `env()` there (see `TRUSTED_PROXIES`).
- `/api/health` hides the commit unless `X-Health-Token` matches `HEALTH_DETAIL_TOKEN`; the deploy
  script sends it. Any change to `/api/health` or the smoke test must keep `scripts/deploy-lib.sh`
  `verify_site` working: CI does not run the deploy scripts.
- The old `~/public_html/robots.txt` and `debug-live.php` were removed; files left in `public_html`
  win over the app's routes, so don't add static files there.

## "Queue worker stopped" email

`ops:watch` (every ten minutes) sends it when no queued job has run for 20+ minutes. Emails, SMS
and alerts wait in the `jobs` table until the worker runs; nothing is lost.

- It releases the worker's schedule lock by itself (a worker killed by the host leaves its lock
  behind), so the worker usually starts again within a minute. A **"Queue worker running again"**
  email follows when it does.
- If no "running again" email arrives within 15 minutes, on the server:
  ```bash
  cd /home/iruali/iruali
  crontab -l | grep schedule:run                     # the cron must run every minute
  php artisan schedule:clear-cache                   # release every schedule lock
  php artisan queue:work --stop-when-empty --tries=5 # send what is waiting now
  php artisan ops:watch                              # should end with "Queue worker running again." or "All good."
  ```
- `php artisan queue:failed` lists jobs that failed for good; `php artisan queue:retry all` resends them.
