# Deploying Dot.HR

Production is `https://hr.infodot.co.za`, on the shared cPanel account that also runs the other Dot apps. Everything goes
through GitHub Actions, by hand: nothing deploys on a push or a merge. Rewritten for the enterprise readiness audit (EA-8,
2026-12-01) from what the workflows do today; the pipeline has been running releases since 2026-11.

| Workflow | Runs | What it does |
|---|---|---|
| `ci.yml` | every PR and push to `main`; called by `deploy.yml` as its gate | `tests` (PHPUnit, PHP 8.4, in-memory SQLite), `quality` (PHPStan level 5 at zero, Pint, `composer validate`, `composer audit`, `npm audit` on runtime dependencies), `a11y` (axe-core over every page at two widths and both themes, `tests/a11y/sweep.mjs`). Any red job stops a deploy before the host is touched. |
| `deploy.yml` | manual: `gh workflow run deploy.yml --ref main -f confirm=deploy` | See "Every release". Refuses any run not started from `main`. |
| `mail-config.yml` | manual: `status`, `copy` or `test` | Mail settings on the host. `copy` brings InfoDot's `MAIL_*` lines into this app's `.env` on the host (values never leave it, never printed); `test` sends one email to the `MAIL_TEST_TO` secret. Owner decision to run `copy`. |
| `drift.yml` | manual, read-only | Compares every tracked file of `main` with the host's copy (sha256). |

## Every release

1. **Back up first.** From the InfoDot repository: `gh workflow run backups.yml -f mode=run -f keys=hr`, then
   `-f mode=verify -f keys=hr`; the verify line must say `hr: verify ok ... integrity=ok`. The nightly 02:40 backup also runs.
2. **Check no other Dot deploy is running** (the account has one shared crontab and one CPU budget).
3. `gh workflow run deploy.yml --ref main -f confirm=deploy`. What it does, in order:
   - **Gate:** the three CI jobs above, on the exact commit the run was started from.
   - **Build:** the frontend is built on the runner and uploaded beside the live build (`public/build.incoming`).
   - **On the host:** a rollback tar of the app folder; the **preflight** line (`database=`, `mailer=`, `dotsso_enabled=`,
     `essential_only_cron=`, with warnings for a `log` mailer or SSO not enforced); a stop **before** maintenance mode if
     `main` moved since the run started; `artisan down`; a consistent **SQLite restore point** (`VACUUM INTO`, checked with
     `integrity_check`, newest five kept as `~/dot-hr-db-<mode>-<time>.sqlite`); the code reset to **the tested SHA**;
     `composer install`; `APP_DEBUG=false` and `APP_ENV=production` forced; the build swapped in; migrations; caches;
     `artisan up`.
   - **Cron:** see below. **Smoke check:** `/`, `/login` (must redirect to `/sso/login`), `/up`, the built assets, no debug
     page. **Exposure probe:** the app folder's `.env`, database, logs and `vendor/` must not be served.
4. Check from outside: `/up` 200, `/login` 302 to `/sso/login`, `/ready` 200 with every check ok.

The host's bot protection sometimes answers the runner's probes with a challenge page, so a red probe is verified from an
ordinary client before it is treated as real.

## A red run

A failure **before** maintenance mode leaves the previous release serving. A failure **after** it leaves the site down on
purpose (an automatic rollback once made things worse on another Dot app) and prints both restore points. Fix the cause and
run again, or restore:

- **Database:** `php artisan down; cp ~/dot-hr-db-deploy-<time>.sqlite <DB_DATABASE path>; rm -f <path>-wal <path>-shm; php artisan up`.
- **Database, once the site runs on MariaDB** (`database=mysql` in the preflight line): the restore point is `~/dot-hr-db-<mode>-<time>.sql.gz`, a
  whole dump that was read back and checked for every table (newest five kept). `php artisan down; gunzip -c <copy> | mariadb <database>; php artisan up`.
- **Code and files:** the rollback tar `~/dot-hr-<mode>-<time>.tgz` (newest three kept) over the app folder, then `php artisan up`.
- **Older data:** InfoDot `backups.yml` archives (`mode=restore-test` proves one restores).

## The host `.env` (owner-held; the pipeline only forces `APP_DEBUG` and `APP_ENV`)

| Key | Value |
|---|---|
| `APP_URL` | `https://hr.infodot.co.za` |
| `APP_KEY` | Generated once and **backed up separately**: contact details, leave reasons, cases, plans, notes and uploaded files are encrypted with it. Never rotate it casually. |
| `DB_CONNECTION`, `DB_DATABASE` | `sqlite` and the absolute path of the database file. WAL, busy timeout and IMMEDIATE transactions are the defaults in `config/database.php` (EA-4). |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | `database` |
| `MAIL_*` | Real SMTP, the same account InfoDot uses (`mail-config.yml copy`). **Production is `log` today: invitations and InfoDot account-claim codes are not delivered** (owner item). |
| `LOG_STACK`, `LOG_LEVEL` | `daily`, `info` |
| `DOTSSO_ENABLED` | `true` (sign-in through InfoDot; local password, 2FA and account deletion are then off) |
| `INFODOT_REDEEM_URL`, `INFODOT_PLATFORM_KEY=hr`, `INFODOT_SERVICE_SECRET` | InfoDot launch, entitlement and membership checks |
| `NOTIFY_INGEST_URL`, `NOTIFY_INGEST_SECRET` | Dot.Notify emails for HR events (blank sends nothing; admins see the state on `/notifications`) |
| `ANALYTICS_INGEST_URL`, `ANALYTICS_INGEST_SECRET` | Daily aggregate figures to Dot.Analytics (`hr:publish-metrics`) |
| `HR_HOLIDAY_CALENDAR` | `ZA` (default) or `none`; `HR_PUBLIC_HOLIDAYS` adds once-off dates |
| `HR_RETENTION_DAYS` and the other `HR_*_RETENTION_DAYS` | Retention periods (see `docs/operations.md`) |
| `DOT_CRON_ESSENTIAL_ONLY` | Unset or `true` while the owner's essential-only order stands (2026-11-27) |

## Cron and the queue

The account has **one shared crontab** for every Dot app, written under a lock with a read-back. Dot.HR uses the
**runner mode**: the deploy writes this app's lines to `~/.dot-cron.d/hr.cron` and InfoDot's bounded runner starts them (at
most four at a time). The lines are `schedule:run` (every minute) and a cron-driven `queue:work --stop-when-empty --tries=3
--timeout=60 --max-time=50`. In runner mode InfoDot's runner decides how often each line starts (the crontab timing is not
used), so the worker's cadence is the runner's; `/ready` fails when queued work waits more than 30 minutes.

**Essential-only order (owner, 2026-11-27).** While `DOT_CRON_ESSENTIAL_ONLY` is true, `schedule:run` runs only the jobs in
`config/dot_cron.php`: the queue worker and heartbeat (`always`) and the two reminder commands that send notices
(`hr:certification-reminders`, `hr:engagement-reminders`). Paused: `hr:purge-expired`, `hr:retention`, `hr:sweep-files` and
`hr:publish-metrics`. `/ready` shows `checks.retention.paused`. `php artisan dot:cron-status` lists both sides.

## Known limits

- InfoDot's backup archive holds the database and `.env` but not uploaded documents and invoices (`uploads=none`); those are
  in the deploy's rollback tar on the same host only. An off-host copy is an owner item.
- A shared cPanel host runs no daemons: no websockets, no long-lived queue worker.
- HR data is personal data. Every backup and restore point is written mode 600 outside the web roots; never copy one off the
  host unencrypted.
