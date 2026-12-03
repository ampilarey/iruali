# Build plan, December 2026: five small jobs

For whoever builds this (written to be handed to another model). Each task is one pull request. A
reviewer checks every pull request against the "Done when" list of its task and the review checklist at
the end before it is merged. Read `AGENTS.md`, `docs/SERVERS.md` and `docs/ESIM_PLAN.md` first.

The owner uses a phone, deploys the live site by hand with `bash ~/deploy-live.sh`, and should never be
asked for a key or password in chat.

## Rules for every task

- Branch from `main`, one pull request per task, never push to `main`. Do not merge your own pull
  request: the reviewer does, and only after all three CI checks (PHPUnit, Playwright checkout,
  Larastan) have **run and passed** on the pull request's head commit. "No checks yet" is not a pass.
- Tests need MariaDB (`sudo mysqld_safe &`, database `iruali_test`). Run the tests you touched, then
  the whole suite. A few file-upload tests fail now and then when run in parallel and pass alone;
  anything else failing is real.
- `./vendor/bin/pint` on the files you touched. Larastan level 5 has no ignore list: no unneeded `?->`
  on a relation, no always-true conditions, write migrations with `function (Blueprint $table) { }`
  closures (an arrow function hides the new column from Larastan).
- Inline scripts are `<script @nonce>`. Throttles are named (`throttle:N,M,name`). Settings are read
  with `config()` or `Setting::get()`, never `env()` outside `config/`.
- Every `__()` string in customer-facing code needs its Dhivehi in `resources/lang/dv.json`
  (`DhivehiTest` fails otherwise). Admin pages are English only.
- A changed Blade or JS class list means `npm run build` and committing `public/build/`.
- A new column that looks personal (name, note, phone, email, address) must be in
  `AnonymiseCommand::COVERED` or in `AnonymiseTest::NOT_PERSONAL`.
- Any page change: open it at 390×844 in Playwright, check `document.documentElement.scrollWidth`
  is 390, and look at the screenshot. Say in the pull request what you looked at and what you did not.
- Admin page headers already show `session('success')` and errors: do not print them again.
- Out of scope for this round: daily eSIM plans (their wholesale charge is unconfirmed), a second
  wholesaler, wallet or points on eSIMs, anything touching BML keys or the live server.

## Task 1: a deploy is not rolled back because the bank refuses the key

**Why.** On 1 to 2 December BML switched off the test key. `iruali:smoke --place-order` then failed at
the card step, `verify_site` (`scripts/deploy-lib.sh`) rolled back three deploys, and the fix for the
resulting error flood could not go live until the owner switched card payment off in Admin. Rolling
the code back cannot repair a key the bank refuses.

**Build.** In `app/Console/Commands/SmokeTest.php`, when the order round trip fails **because BML
refused the API key** (HTTP 401 or 403 from BML when the test payment is created), report those steps
as `SKIP` with the reason "BML refused the API key" and a loud warning, and let the smoke test pass.
Reuse `App\Services\BmlConnect` (see `wasRefused()` and `keyAccepted()`); add a matching check for
the create call if one is needed rather than parsing messages in the command. The smoke order placed
before the failure must still be cancelled and its stock restored, as today.

Everything else stays a failure: BML answering 5xx or timing out, our own exception, the pay page not
loading with a key BML accepts, the order not appearing or not cancelling.

**Done when**
- A test: card on, BML answering 401 to the create call → exit code 0, the card steps shown as SKIP
  with that reason, no order left pending, stock as before.
- A test: BML answering 500 → still a failure.
- The existing "card payments are off" skip and the "no product on sale" skip are unchanged.
- `scripts/deploy-lib.sh` `verify_site` needs no change, or its change is explained (CI does not run
  the deploy scripts: read them by hand).
- `docs/SERVERS.md` says, in one short paragraph, what a deploy does when the bank refuses the key.

## Task 2: staff can see which version is live and how the last deploy went

**Why.** The owner deployed three times; all three were rolled back and nothing told them. From
outside, the live version could not be told either: `/api/health` only gives the commit with the
`X-Health-Token` header (keep that as it is).

**Build.** On the admin dashboard's system checks (`resources/views/admin/dashboard.blade.php`, admins
only) add a "Version" row: the short commit and time from `storage/app/deploy-stamp.json`, and the
result of the last deploy read from the last `deploy` line of `storage/app/deploys.log`. If that line
says `status=rolled-back`, show it as a failing check with the plain sentence "The last deploy was
rolled back: the site is still on the older version. Send the deploy's last lines to whoever looks
after the site." The dashboard already folds the checks away and shows a badge when one fails: this
row must count towards that badge. Read the two files in a small class under `app/Support/` so the
view stays simple; both files may be missing (a fresh install), which shows "not recorded", not an error.

**Done when**
- Tests for: stamp and an `ok` line; a `rolled-back` last line (failing check, badge shows); both
  files missing; a non-admin staff role does not see the row.
- Nothing of the commit is added to the public `/api/health` body.
- Checked at 390×844.

## Task 3: accounts nobody ever signed in to are cleared

**Why.** Since pull request #215 an account is made when someone who is not signed in pays for an
eSIM (`App\Services\Esim\EsimAccount`, `users.provisional_at`). One that is never signed in to keeps
a name, email and mobile for no reason.

**Build.** A command `accounts:purge-provisional`, scheduled daily in `routes/console.php`. It takes
accounts with `provisional_at` older than 180 days (option `--days`) whose every eSIM is over
(`EsimOrder::isOver()` or cancelled or failed) and that have no other orders, no wallet balance, no
loyalty points, and are not staff or sellers. For each: the orders stay as records (set
`orders.user_id` and `esim_orders.user_id` to null so they are guest orders again; `guest_email`,
`guest_name` and the private link are already on the order), then the account is removed the way
`AnonymiseCommand` / `CustomerAccountService` already remove a customer (reuse that code; do not
write a second deletion path). A `--dry-run` option lists what would go.

**Done when**
- Tests: an old unused provisional account goes and its order still opens through
  `Order::esimLink()`; one with an eSIM still running stays; one that signed in (`provisional_at`
  null) stays; one with a second order stays; `--dry-run` changes nothing.
- The run is written to the audit log with a count, no personal details.
- `docs/ESIM_PLAN.md` "Not built" line about this is updated.

## Task 4: the "most travelled" country order is set in Admin

**Why.** `/esim` shows eight countries before "Show all"; their order comes from a fixed list,
`config('esim.common')`. The owner should be able to change it.

**Build.** In Admin → Travel eSIMs → Prices and selling (`resources/views/admin/esim/index.blade.php`,
`Admin\EsimController::saveSettings`), a field "Countries listed first" beside "Destinations shown
first": codes separated by commas, validated and normalised exactly like `esim_featured`. Stored as
the setting `esim_common`; empty means the list in `config/esim.php`. `Customer\EsimController::index`
reads the setting first. Featured countries are still left out of that top part, as now.

**Done when**
- Tests: the setting changes the order on `/esim`; empty falls back to the config list; a bad value
  is refused with the same kind of message as `esim_featured`.
- The field's help text says in one line what it does and that featured countries are skipped.
- Admin page checked at 390×844 (it has a wide table: it must not scroll the page sideways).

## Task 5: day and country counts in Dhivehi

**Why.** In Dhivehi the eSIM pages still say "7 days", "5 days left" and "42 countries" in English.

**Build.** Add Dhivehi for the `trans_choice` strings the eSIM pages and eSIM notifications use
(`:count day|:count days`, `:count day left|:count days left`, `:count country|:count countries`,
and any other found by searching `trans_choice(` under `resources/views/esim`,
`resources/views/orders/_esim.blade.php` and `app/Notifications/Esim*.php`). Check how other plural
strings are written in `dv.json` (both forms are given, separated by `|`). If `DhivehiTest` does not
look at `trans_choice()` calls in customer code, extend it so a missing one fails.

**Done when**
- `/esim`, a destination page, My eSIMs and the order page's eSIM section show these counts in
  Dhivehi when the language is Dhivehi; English is unchanged.
- `DhivehiTest` covers `trans_choice()` strings, or the pull request says why it cannot.
- Screenshots at 390×844 in Dhivehi looked at for the plan picker's buttons (the text is longer).

## Review checklist (the reviewer runs this on every pull request)

1. The three CI checks ran on the head commit and passed.
2. The diff does only what the task says. No drive-by refactors, no new dependencies.
3. Each "Done when" line is met by a test or by something the pull request shows.
4. The tests would fail without the change (read them, do not trust the names).
5. Money, stock and personal data: nothing is charged, refunded, deleted or sent that the task did
   not ask for. Task 3 especially: read the query that chooses accounts line by line.
6. Phone layout: the pull request says what was opened at 390×844 and the reviewer opens one page.
7. `public/build/` matches the sources (the Playwright check fails otherwise).
8. The pull request text is plain enough for the owner: what changed, what to do after deploying,
   and anything not done or not checked.

## Order

Tasks 1 and 2 first (they protect every later deploy), then 3, then 4 and 5 in either order. Each is
independent of the others.
