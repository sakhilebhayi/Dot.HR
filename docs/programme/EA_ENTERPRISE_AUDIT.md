# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.HR)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), run on Dot.HR on 2026-12-01. The structure follows InfoDot R-72
(`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.

**What was audited:** `main` at `4891d74`. `gh repo view` confirms `main` is the default branch. This is also what production runs: deploy
run 46040380475 (2026-11-27) ended with `Deployed: 4891d74`. Live site: `https://hr.infodot.co.za`. Deploys are manual only
(`deploy.yml`, `workflow_dispatch`), so merging does not deploy.

**Method:**
- Three read-only code audits ran in parallel:
  - security, tenancy and POPIA;
  - functional correctness, performance and code quality;
  - email, notifications, cron and operations.
- Every Critical and High finding was re-checked against the code. Six were reproduced with throwaway tests on in-memory SQLite, kept
  outside the repository: S-01, D-02, T-04, F-01, F-02 and F-03.
- The tooling: the full PHPUnit suite, the frontend build, PHPStan, Pint, `composer audit`, `composer validate` and `npm audit`.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO sign-in path, exposure probes, mail DNS, the last deploy
  log and the InfoDot `backups.yml` inventory.
- A rendered pass on a local copy (SQLite, fictional seed data from `DatabaseSeeder`):
  - an axe-core sweep (WCAG 2.2 A/AA) of 48 pages at 1440 and 390 px in light and dark: 191 page states;
  - screenshots of the main pages.

Nothing in production was changed and no real data was touched.

**The repository is public.** Exploit detail for the security findings is kept out of it, in the owner's private audit folder
(`~/Dot/hr-audit-private/SECURITY_DETAILS.md`). For the open Critical and the identity Highs, this file gives only the class of the
problem and the fix phase. Code references follow once EA-1 has shipped.

`tests/Feature/EnterpriseReadinessTest.php` predates this brief. It was treated as evidence, not as the audit. It covers `/ready`,
retention logic, the data export, the restore check and one throttle. It runs retention with cron forced on (`phpunit.xml:24`), so it
does not exercise the production pause (D-03).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 268 named web routes, all classic controllers and Blade. Livewire is used only for the header search, the notification bell and the Jetstream profile and team pages. 61 models, 21 HR services, no app file over 353 lines | `route:list`, file counts |
| PHP tests | **786 tests: 785 pass, 1 skipped**, 4,837 assertions, 26 s on SQLite. CI runs them on SQLite only. Locally the suite stops with "premature end of PHP process" under PHP's default 128 MB memory limit; it passes with 1 GB (CI is unaffected) | `phpunit` |
| Static analysis | PHPStan level 5: **58 errors**, mostly untyped relation generics, plus dead code in `EcosystemAuthController.php:208-214`. Not run in CI | `phpstan analyse` |
| Style | `pint --test` fails on 1 file (`bootstrap/providers.php`). Not run in CI | `pint --test` |
| Dependencies | `composer audit`: **15 advisories in 7 packages**, all at runtime: laravel/framework, symfony/http-foundation ×5, http-kernel ×2, mailer ×2 (one STARTTLS downgrade), mime (header injection), routing ×3 (one path-based access-control bypass), yaml. `composer validate` passes. `npm audit`: 0 in production dependencies, 7 in build-time dependencies (2 critical, 3 high) | audits |
| Build | `npm run build` succeeds: CSS 8.7 KB gzip, JS under 1 KB gzip | `vite build` |
| Production database | **SQLite**, 832 KB. The InfoDot `backups.yml` inventory lists key `hr` as `sqlite 832.0K`, newest archive `20261201-024029` (nightly, 02:40). The SQLite connection is untuned (`busy_timeout`, `journal_mode` and `synchronous` all null, `DEFERRED` transactions), and sessions, cache and queue share the file | `config/database.php:35-44`; backups run 46668648838 |
| Live headers | CSP **enforced** and nonce-based, with a report URI, but it allows `'unsafe-eval'`, `connect-src wss: https:` and `form-action 'self' https:`. HSTS 180 days, no `includeSubDomains`. `X-Frame-Options: SAMEORIGIN`, nosniff, Referrer-Policy, Permissions-Policy. No `X-Powered-By` | `curl -I` |
| Live cookies | `dothr-session`: secure, httponly, `samesite=lax`, 2 hours. `XSRF-TOKEN`: secure, lax | `curl -I` |
| Live sign-in | `/login` and `/forgot-password` 302 to `/sso/login`. `/register` 302 to `/sso/login?screen=register`. `/sso/login` 302 to InfoDot's authorize URL (PKCE S256, `openid profile email`) | `curl` |
| Live exposure | `.env`, `.git/config` and `storage/logs/laravel.log` return 403. `vendor/*` returns 404. A bogus route gets a branded 404. `/api/user` returns 401. **`/.well-known/security.txt` returns 404.** `/ready` is public and reports the database, pending migrations, cache, storage and scheduler (last beat 10 s earlier) | `curl` |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address. DKIM `default._domainkey` present | `dig` |
| Accessibility (axe) | **172 of 191 page states clean.** Serious failures: button contrast on 4 pages, nested interactive controls on the dashboard decision list, and scrollable tables that can't be reached by keyboard on 2 pages. 45 of 48 pages share the bare title "Dot.HR". 5 pages have no `h1`. No horizontal overflow at 390 px on any page | sweep |
| Response times | **None recorded**, on any engine | none |

## 2. Initial scorecard (the brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **5.5** | **One Critical (S-01) and five Highs.** The engineering underneath is strong:<br>• a fail-closed team scope (`HasTeamScope`, `1 = 0` without a member), so cross-company IDs return 404;<br>• one authorisation source (`HrAccess`), with managers kept from contact details and leave reasons;<br>• field encryption (`SensitiveText`) on contact details, leave reasons, cases, plans, reviews and remuneration, with a keyed email blind index;<br>• no ID, tax or bank fields stored at all;<br>• encrypted, MIME-checked, hash-verified documents behind a sandboxed download;<br>• an append-only audit log that records views as well as changes;<br>• a strict SSO client.<br>**No cross-company IDOR was found.** The damage is all within one company:<br>• a member can take over another employee's self-service record (S-01);<br>• removal in InfoDot does not remove access here (T-01, T-02);<br>• one owner can wipe a company's HR records (D-02);<br>• the privacy notice is materially wrong (D-01);<br>• retention is paused (D-03);<br>• erasure leaves files behind (D-04);<br>• 15 framework advisories (S-06). |
| Functional correctness and regression stability | 15% | **6.5** | The leave engine is careful: transactions, row re-reads, balance re-checks on approval, and "available" kept apart from "remaining". Hiring from an offer is idempotent. About 30 unique constraints, plus 785 passing tests.<br>But three Highs were reproduced:<br>• removing an employee takes down three admin pages (F-01);<br>• approved timesheets send stale hours to payroll (F-02);<br>• payroll sign-off dead-ends on invisible items (F-03).<br>Other state machines lack locks or transactions (F-07), and the tests pin the timezone to UTC, which hides date bugs (F-10). |
| UX/UI quality and usability | 15% | **7.0** (partially verified) | "The Register" design is calm and consistent at 1440 and 390 px in both themes, with role-aware landings, one primary action per page and no overflow.<br>Points lost on:<br>• Jetstream profile and team pages that offer local email, password, 2FA and delete controls to people who only sign in through InfoDot (U-01);<br>• a notification bell that can't open what it lists (E-02);<br>• avatars blocked by the app's own CSP (U-02);<br>• a bare 404 on My work for people with no employee record (U-03).<br>Checked with fictional seed data, not a live company. |
| Accessibility | 10% | **6.5** (partially verified) | 172 of 191 states are axe-clean, and the shell has a skip link, labelled navigation and reduced-motion handling.<br>Points lost on:<br>• serious failures on 6 pages (A-02, A-03, A-04);<br>• non-descriptive page titles (A-05);<br>• missing `h1` (A-06);<br>• no accessibility check in CI (A-01);<br>• no manual keyboard or screen-reader pass recorded. |
| Email and notification reliability | 10% | **5.5** | The Dot.Notify client is well built: queued after commit, never throws, retry with backoff, a circuit breaker, HMAC signatures, stable idempotency keys, and payloads without reasons or contact details. Recipients are scoped correctly.<br>But:<br>• the production mailer can't be confirmed and defaults to `log`, which would stop invitations and SSO claim codes (E-01);<br>• every HR email depends on Notify wiring that isn't visible (E-04);<br>• employees get no in-app notice of leave decisions (E-03);<br>• the bell is a dead end (E-02);<br>• DMARC is `p=none` (E-05). |
| Performance and scalability | 10% | **6.5** | Lazy loading is forbidden outside production, so N+1 queries fail the tests. Exports are streamed, and outbound events are queued. Fine at SME scale.<br>But:<br>• production is an untuned SQLite file that also holds sessions, cache and the queue, where `lockForUpdate` does nothing (P-01);<br>• only 4 lists paginate (P-02);<br>• no response time or concurrency figure exists (M-01). |
| Code quality and architecture | 10% | **7.0** | Thin controllers over a clear Services/Actions layer, small files and consistent conventions.<br>Points lost on:<br>• 58 PHPStan errors, with neither PHPStan nor Pint in CI (Q-02);<br>• docs that contradict the code on the framework version, the database, cron and the queue (Q-03);<br>• unused Scout, Reverb and Anthropic config (Q-04);<br>• 51 named routes no test reaches (Q-07). |
| Infrastructure and operational reliability | 10% | **6.0** | Deploy engineering is strong: a 600-mode rollback tar, maintenance mode with a trap, forced production settings, an atomic asset swap, a flock-serialised crontab write with read-back, smoke checks, an exposure probe, and `/ready` health. Nightly encrypted database backups exist.<br>Points lost on:<br>• a CI gate that runs PHPUnit only (O-02);<br>• no required checks on `main` (O-03);<br>• Dependabot off on a public repo with 15 runtime advisories (O-04);<br>• deploy not pinned to the tested commit (O-05);<br>• no proven off-host copy and no proof that documents are in the backup (O-01);<br>• stale runbooks (O-06). |
| **Weighted total** | 100% | **6.3 / 10** | |

**Gate: failed.** S-01 is an open Critical, so under the brief no score can stand as a readiness verdict until it is fixed and retested.
Nine Highs must also be resolved before the target can be claimed:
- four in security and data protection: T-01, T-02, D-01, D-02;
- three functional: F-01, F-02, F-03;
- one in email: E-01;
- one in performance: P-01.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built. Here the essential list is
  **not empty and is correct for mail**: it names the two reminder commands, `hr:certification-reminders` and
  `hr:engagement-reminders`, which send notices. The queue worker and the heartbeat always run. `EssentialCronTest` checks that every
  listed name matches a scheduled job. The side effect is D-03: the two retention jobs are paused.
- **Backups:** InfoDot's `backups.yml` (mode=run, then mode=verify, key `hr`) is the pre-deploy backup for every EA deploy. The nightly
  02:40 run is installed and current.
- **Branch protection** and repository security settings are the owner's call (O-03, O-04).

## 3. Findings register

Severity follows the brief. **Owner** marks an item that needs the owner's access, credentials, DNS or a decision. Where the repo is
public and the issue is open, exploit detail is held privately.

### Security and data protection

| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **Critical** | An ordinary member of a company can gain access to another employee's self-service record, and act as them, through a weakness in how accounts are linked to employee records. Reproduced locally. | Private file. Fixed in EA-1 |
| T-01 | **High** | A person removed from a company in InfoDot keeps their Dot.HR membership and role on one of the sign-in paths. Membership is reconciled only on the legacy launch path, and there is no membership-change webhook. | Private file. Fixed in EA-1 |
| T-02 | **High** | Membership and roles of InfoDot-linked company teams can still be managed locally (Jetstream invitations and roles), bypassing InfoDot as the authority, and nothing reconciles them. | Private file. Fixed in EA-1 |
| D-02 | **High** | Deleting a team, or deleting the account of the user who owns it, permanently removes every HR record of that company through foreign-key cascades. There is no password re-confirmation on team deletion, no audit entry, no soft delete, and nightly backups are the only way back. Reproduced locally. | `DeleteTeam.php` (`$team->purge()`); `DeleteUser.php:33-39`; 56 `team_id … cascadeOnDelete` keys; `config/jetstream.php:65` |
| D-01 | **High** | The privacy notice ("Last updated: 7 August 2026", `resources/markdown/policy.md`) is materially wrong (POPIA s18):<br>• it says there is no automated data sharing, though data goes to InfoDot, Dot.Notify and Dot.Analytics;<br>• it says any team member can view employment records;<br>• it says removed data is removed, though it is soft-deleted, kept 3 years, and the purge is paused;<br>• it leaves out cases and grievances, improvement plans, exit interviews, remuneration, recruitment, attendance and documents;<br>• it names "BluePin Inc" as the responsible party (**Owner**: confirm the legal name). | `policy.md:1,23-32,36,49,57` |
| S-02 | Medium | Companion to S-01: the SSO and legacy matchers trust a locally editable email. One person can block another's first sign-in, and an older account without an InfoDot id can be attached to the wrong identity. | Private file. Fixed in EA-1 |
| S-03 | Medium | Local credential surfaces stay live beside SSO: profile email, password change, 2FA, password confirmation, account deletion and team management. The production value of `DOTSSO_ENABLED` is not recorded anywhere; the package default is false, which would also re-open local `/login`. **Owner**: confirm `DOTSSO_ENABLED=true` on the host (live `/login` behaviour suggests it is on) | `config/fortify.php:149-153`; `dotsso.php` |
| S-04 | Low | Sessions started through the legacy `/auth/ecosystem` handoff never record `dotsso.session`, so an InfoDot global sign-out doesn't end them | `EcosystemAuthController.php:141-152`; `EnforceSsoRevocation.php:23-25` |
| S-05 | Low | Hardening:<br>• `/ready` is public and shows the pending migration count and scheduler age;<br>• CSP allows `'unsafe-eval'`, wide `connect-src` and `form-action`;<br>• HSTS is 180 days without `includeSubDomains`;<br>• `SESSION_ENCRYPT=false`;<br>• Sanctum tokens never expire and `/api/user` returns the whole user row;<br>• the audit log is append-only in the application only. | `ReadyController.php:20-45`; `SecurityHeaders.php:76`; `config/sanctum.php:53`; `routes/api.php:6-8` |
| S-06 | Medium | 15 published advisories in 7 locked runtime packages, including a symfony/routing path-based access-control bypass, a symfony/mailer STARTTLS downgrade and a symfony/mime header injection | `composer audit` |
| T-03 | Medium | Hiring managers can read every role's applications, notes, interview feedback and candidate emails, and the company-wide candidate search. The code comment says they are limited to their own roles | `HrAccess.php:111-115`; `CandidateController.php:19-38`; `ApplicationController.php:28-31` |
| T-04 | Medium | Everyone owns a personal workspace and every workspace owner counts as an "employer". So the `employers` profile visibility protects nothing, and recruiting is open to teams no InfoDot company stands behind. Reproduced locally | Private file. Fixed in EA-1 |
| T-05 | Low | A case is visible to an HR admin who is its subject or respondent unless it is marked restricted (plans already exclude this) | `HrAccess.php:138-151` vs `189-194` |
| T-06 | Low | Supervisors can record or correct their own attendance and book their own training. Timesheet and training decisions already refuse this | `AttendanceController.php:44-70`; `TrainingController.php:49-70` |
| T-07 | Low | Creating a contractor skips the per-company email uniqueness check and the account linker, so a duplicate address returns a 500 | `ContractorController.php:212-227` |
| D-03 | Medium | `hr:purge-expired` and `hr:retention` are paused by the essential-only cron order. Soft-deleted employees, ended applications, old time records and read notices are kept past their periods (POPIA s14), and `docs/operations.md` still says they run (**Owner**: decide whether retention counts as essential) | `config/dot_cron.php:18-22`; `routes/console.php:12,15` |
| D-04 | Medium | Erasure is incomplete:<br>• purge and cascades delete document and invoice rows but leave the encrypted files on disk;<br>• terminated employees, documents and the audit log (which holds IPs) never expire;<br>• SSO users have no self-service deletion (Jetstream's needs a password);<br>• there is no operator "erase this person" action;<br>• the 3-year employee purge cascades away cases that should be kept 5 years. | `Documents.php:34-36`; `PurgeExpiredHrRecords.php:80-88`; `EncryptedFiles.php` (no delete) |
| D-05 | Low | Encryption at rest is uneven: offer pay and terms, application notes, interview feedback, engagement rates and invoice amounts are plaintext. Queued Notify payloads carry the leave type (which can be "Sick leave") | `Offer.php:42-49`; `ApplicationNote.php:21`; `NotifyClient.php:125-150` |

### Functional correctness

| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **High** | Removing an employee who has an open lifecycle checklist, a training record or a submitted timesheet makes `/lifecycle`, `/training` and `/timesheets` return 500 for the whole company until they are restored. Reproduced (all three 500) | `Timesheet.php:45`, `TrainingRecord.php:76`, `LifecycleChecklist.php:54` (no `withTrashed`); `timesheets/index.blade.php:24,55`; `training/index.blade.php:23,56,196`; `lifecycle/index.blade.php:34` |
| F-02 | **High** | A timesheet's total is frozen when it is submitted. A supervisor's correction before approval doesn't change it, so the stale figure is approved and exported to payroll, and the sign-off fingerprint hashes the same stale numbers. Reproduced (approved 120 min, actual 540) | `Workforce.php:142-145,186-236`; `PayrollInputs.php:63` |
| F-03 | **High** | Payroll sign-off is blocked by pending leave, submitted timesheets and open clock-ins of removed employees, which the lists hide, so HR can't find or clear them. Reproduced | `PayrollInputs.php:117-121`; `LeaveRequestController.php:34-35`; `EmployeeController.php:178-186` |
| F-04 | — | Merged into D-02 (team and account deletion) | |
| F-05 | Medium | The Insights leave-by-month figures shift a month on the 29th to 31st (`createFromFormat('M Y')` without `!`) | `Insights.php:124` |
| F-06 | Medium | In a one-admin company, leave the admin files or takes can never be approved (a second admin is required and there is no override). Approved leave can't be revoked, only deleted | `LeaveRequestPolicy.php:72-94`; `CancelLeaveRequest.php:19` |
| F-07 | Medium | Outside leave and hiring, state changes check then act with no row lock and often no transaction:<br>• case decisions and appeals;<br>• training decisions (a double submit creates duplicate certifications);<br>• shift swaps;<br>• offer withdraw and decline, which can overwrite an accepted offer;<br>• timesheet decisions;<br>• resignation acknowledgement. | `Cases.php:137-215`; `TrainingController.php:82-147`; `ShiftSwaps.php:120-147`; `ApplicationController.php:296-301` |
| F-08 | — | Merged into D-04 (retention conflict and orphan files) | |
| F-09 | Medium | Public holidays, weekend days and the leave-year start are global settings, not per company, and the holiday list ships empty, so leave is deducted on public holidays unless an operator fills it in | `config/hr.php:77-82` |
| F-10 | Medium | "Today" mixes UTC and business-local time in leaving, vacancies, employee status and the dashboard. The suite pins the zone to UTC, which hides it | `Leaving.php:38,48`; `Vacancy.php:96,107`; `phpunit.xml:26` |
| F-11 | Low | Approving leave doesn't flag shifts already rostered on those days (the reverse is checked) | `DecideLeaveRequest.php` vs `Workforce.php:52-61` |
| F-12 | Low | Double submits create duplicate offers and shift-swap offers (check, then insert, with no unique key) | `ApplicationController.php:246-275`; `ShiftSwaps.php:38-40` |
| F-13 | Low | A leave range has no maximum length and is counted day by day | `SubmitLeaveRequest.php`; `LeaveCalendar::count` |
| F-14 | Low | The bell binds a `notifications-refresh` event to "mark all read"; any future refresh would wipe unread state | `NotificationBell.php:38-39` |

### UX/UI and accessibility

| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | Medium | The Jetstream profile and team pages (unstyled next to The Register) offer email change, password change, 2FA, account deletion and team deletion to people who only sign in through InfoDot. This ties to S-01, S-03 and D-02 | screenshots `/user/profile`, `/teams/1` |
| U-02 | Low | Team member avatars load from `ui-avatars.com`, which the app's own CSP blocks, so they show as broken images and log console errors | console on `/teams/1` |
| U-03 | Low | My work answers a bare 404 for a signed-in person who has no linked employee record, instead of explaining how linking works | `/my-work`, `/my-work/my-data` |
| A-01 | Medium | No accessibility check runs in CI, and there are no browser or end-to-end tests | `ci.yml` |
| A-02 | Medium | Button text contrast fails WCAG AA (serious) on the audit log, a leave request, the team page and the profile, in both themes: 12 states | axe `color-contrast` on `.dot-btn` |
| A-03 | Medium | The dashboard's decision list nests interactive controls inside an interactive row (serious): 4 states | axe `nested-interactive` |
| A-04 | Low | The scrollable tables on Access and the audit log can't be reached by keyboard | axe `scrollable-region-focusable` |
| A-05 | Medium | 45 of 48 pages have the same `<title>` "Dot.HR", so screen-reader and tab users can't tell pages apart (WCAG 2.4.2) | sweep |
| A-06 | Low | The privacy, terms, cookies, profile and team pages have no `h1` | sweep |

### Email and notifications

| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** (until confirmed) | The production mailer can't be confirmed: the config default and `.env.example` are `log`, and no deploy log prints it. Under `log`, team invitations and SSO claim codes never arrive (a person with an existing unlinked account can't finish linking), and codes and signed links land in `laravel.log`. Other Dot apps had exactly this (**Owner**: approve copying InfoDot's `MAIL_*`, as done for Dot.Files and Dot.Design) | `config/mail.php:17`; `.env.example:44`; `HrProvisioner.php:66`; `InviteTeamMember.php:37` |
| E-02 | Medium | The bell never opens the item a notice is about (clicking only marks it read). There is no notifications page, and only the latest 10 are shown | `notification-bell.blade.php`; `NotificationBell.php:18` |
| E-03 | Medium | An employee gets no in-app notice when their leave is approved or denied. Only the Notify email fires, and nothing happens if Notify isn't wired | `DecideLeaveRequest.php:34-56` |
| E-04 | Medium | Every HR-event email depends on Dot.Notify wiring that can't be seen from here: the URL and secret on the host, each company's InfoDot link, and the event switched on in Notify. If any piece is missing, nothing goes out and nothing says so (**Owner**: confirm) | `config/services.php:41-46`; `operations.md:105-109` |
| E-05 | Medium | DMARC `p=none` with no `rua`; SPF softfail (**Owner**: DNS) | `dig` |
| E-06 | Low | Notify email titles reveal HR matters ("A new grievance was lodged", "HR received your resignation"), and leave emails carry the leave type | `ForwardNoticesToNotify.php:83-87` |
| E-07 | Low | The team invitation sends synchronously with no catch: an SMTP failure gives a 500 and leaves an orphan invitation | `InviteTeamMember.php:31-37` |
| E-08 | Low | No per-user notification preferences and no split between mandatory and optional notices | none |
| E-09 | Low | The reminder commands send first and record `reminded_at` afterwards, so a crash between the two re-sends the reminder | `RemindExpiringCertifications.php:48-63` |

### Cron and queue

| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| C-01 | — | Same as D-03 (retention paused) | |
| C-02 | Low | The worker's cadence lives in InfoDot's cron runner (runner mode), not this repo. Failed jobs are neither monitored nor pruned, and `/ready` shows no queue backlog | deploy log 46040380475; `SendNotifyEvent.php:66-68` |
| C-03 | Low | The worker's `--timeout=90` equals `retry_after=90`; Laravel needs the timeout lower | `deploy.yml:493`; `config/queue.php:43` |

### Performance and scalability

| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | **High** | Production runs SQLite with `busy_timeout`, `journal_mode` and `synchronous` unset and `DEFERRED` transactions. Sessions, cache and the queue share the same file. The leave engine's row locks (`lockForUpdate`) do nothing on SQLite, so concurrent writes can fail with "database is locked" instead of waiting | `config/database.php:35-44`; `.env.example:27-37`; backups inventory |
| P-02 | Medium | Only 4 lists paginate (employees, leave, audit log, jobs). Cases, certifications, requests, plans, reviews, applications and training budgets load their whole history | `CaseController.php:34-39`; `TrainingBudgets.php:27` |
| M-01 | Medium | No response-time or concurrency figure exists for any page or for the production engine | none |

### Code quality

| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | Low | CI tests SQLite only. That matches production, but the migrations carry PostgreSQL and MySQL branches nobody runs, and the docs still call PostgreSQL the target |
| Q-02 | Medium | PHPStan level 5 reports 58 errors and Pint fails on 1 file; neither runs in CI |
| Q-03 | Medium | Docs contradict the code:<br>• "Laravel 12" in `composer.json`, the README and the wiki, but the lock has 13.37;<br>• the README says production is PostgreSQL;<br>• `deployment.md` says there are no cron lines and no analytics and lists long-merged PRs as open;<br>• the `deploy.yml` header says nothing is scheduled. |
| Q-04 | Low | Unused dependencies and config: `laravel/scout`, `laravel/reverb` (with `BROADCAST_CONNECTION=reverb` in `.env.example`) and `services.anthropic` |
| Q-05 | Low | Dead code: `/api/user` (the API feature is off), an unused `navigation-menu.blade.php` linking a non-existent route, and an unreachable branch in `EcosystemAuthController` |
| Q-06 | Low | `.env.example` is not production-safe (`APP_DEBUG=true`, `LOG_LEVEL=debug`, `LOG_STACK=single`), and `composer setup` copies it as-is |
| Q-07 | Low | 51 of 268 named routes are reached by no test, including case appeals and closing, offer send and withdraw, roster assign, review skips and cycle close, and certificate verify |

### Operations and CI

| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | Medium | Nightly encrypted database backups exist (InfoDot `backups.yml`, key `hr`, 02:40). Not shown:<br>• that the encrypted HR documents and contractor invoices under `storage/app/private` are in the archive;<br>• that any copy lives off the host;<br>• a restore drill.<br>The deploy's own restore point is a tar of the app folder, taken while the site is still up. | yes (off-host target) |
| O-02 | Medium | The CI gate is PHPUnit only. Missing:<br>• PHPStan and Pint;<br>• `composer audit` and `npm audit`;<br>• a frontend build on PRs;<br>• browser, end-to-end and accessibility checks. | |
| O-03 | Medium | Branch protection on `main` has no required status checks and no required reviews | yes |
| O-04 | Medium | Dependabot alerts and security updates are off and there is no `dependabot.yml`, on a public repository with 15 runtime advisories | yes (settings) |
| O-05 | Medium | Deploy is not pinned to the commit CI tested. CI and the asset build run on the dispatched ref, then the host runs `git reset --hard origin/main` | |
| O-06 | Medium | `deployment.md`, `operations.md` and the `deploy.yml` header describe cron, the queue and backups as they were months ago. Runner mode and `DOT_CRON_ESSENTIAL_ONLY` are not documented | |
| O-07 | Low | CI's concurrency group is shared with the deploy's call to `ci.yml`. A deploy cancelled main's push CI for the live commit (run 46040374882) | |
| O-08 | Low | No `security.txt` and no `SECURITY.md` (other fleet hosts serve one) | |
| O-09 | Low | `ci.yml` has no `permissions:` block. Actions are pinned by tag, and Node 20 deprecation warnings show | |
| O-10 | Low | Old secret files (`.env.bak-secrets`, `.env.before-dotsso.*`) sit in the app folder and are copied into every rollback tar (they answer 403 over the web) | yes |
| O-11 | Low | The production `LOG_LEVEL` and `LOG_STACK` are unknown; `.env.example` ships `debug` and `single` | yes (host `.env`) |

## 4. Remediation plan

Order follows the brief (Phase 11): Critical and access control first, then data integrity, then communication, UX and performance.
One PR per phase. Each is merged on green CI only with the owner's go-ahead, and deployed only on the owner's instruction. Before each
deploy, InfoDot `backups.yml` runs with `mode=run` and then `mode=verify` (key `hr`), and no deploy overlaps another Dot deploy. Every
fix gets a regression test. Each phase re-runs the full suite, and from EA-6 on also the axe sweep, to check the fix added no new
problem. On Dot.Design, a fix that held a SQLite write lock broke concurrent saves; EA-4 is tested for exactly that.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1** Identity and access (ship first) | Close the Critical:<br>• account linking only from InfoDot-verified identity;<br>• profile email locked under SSO;<br>• every auto-link audited.<br>Then:<br>• reconcile membership on every SSO sign-in, and add a signed membership-change webhook if InfoDot can send one;<br>• InfoDot-linked teams managed only from InfoDot;<br>• local password, 2FA and delete surfaces off under SSO;<br>• personal workspaces are not employers and cannot publish jobs;<br>• hiring managers scoped to their roles;<br>• the legacy handoff joins global sign-out;<br>• framework and symfony updates (`composer audit` clean). | S-01, S-02, S-03, S-04, S-06, T-01, T-02, T-03, T-04 |
| **EA-2** Data integrity | • Company and account deletion: blocked while HR records exist, or turned into an audited, re-confirmed, recoverable close, with HR keys set to `restrictOnDelete` instead of cascading;<br>• removed employees no longer break pages or block payroll (`withTrashed` relations, open items closed on removal, sign-off lists the blockers);<br>• timesheet corrections after submit;<br>• locks and transactions on the case, training, swap, offer and leaving state changes;<br>• duplicate-submit guards;<br>• T-05 to T-07. | D-02, F-01, F-02, F-03, F-07, F-12, T-05, T-06, T-07 |
| **EA-3** POPIA and retention | • A privacy notice rewritten from a data register (categories, purposes and lawful basis, recipients, retention schedule, access and erasure routes); **the wording needs owner approval before deploy**;<br>• an owner decision on retention under essential-only cron;<br>• file deletion with purges and an orphan-file sweep;<br>• expiry for terminated staff, documents and audit-log IPs;<br>• an operator "erase subject" command and a self-service deletion request for SSO users;<br>• case retention kept apart from the employee purge;<br>• pay and notes encrypted;<br>• a neutral leave category sent to Notify. | D-01, D-03, D-04, D-05, E-06 |
| **EA-4** Database and operations | • SQLite WAL, `busy_timeout` and `IMMEDIATE` transactions, with a preflight check and a concurrency test (leave, timesheets, sessions);<br>• deploy pinned to the tested `main` SHA;<br>• a consistent database copy (`VACUUM INTO`) after maintenance mode starts;<br>• documents confirmed in the backup;<br>• queue backlog and failed jobs in `/ready`, plus `queue:prune-failed`;<br>• worker timeout below `retry_after`;<br>• the CI concurrency fix;<br>• a first measured baseline of response times and concurrency. | P-01, M-01, O-01 (repo part), O-05, O-07, C-02, C-03 |
| **EA-5** Communication | • A mailer preflight line that warns on `log`;<br>• the `mail-config` copy of InfoDot's `MAIL_*` (**owner approval**) and one test send;<br>• the bell opens its item, plus a notifications page with paging;<br>• an in-app notice to the employee on leave decisions;<br>• the invitation queued after commit with a failure path;<br>• the reminder order fixed;<br>• the bell event fixed;<br>• email on or off shown to admins;<br>• per-user preferences for optional notices. | E-01, E-02, E-03, E-04 (repo part), E-07, E-08, E-09, F-14 |
| **EA-6** UX and accessibility | Through the installed design skills inside The Register direction, with the Impeccable check before it is called done:<br>• profile and team pages brought into The Register and cut to what SSO users can actually do;<br>• contrast, nested controls, focusable tables;<br>• a descriptive title and one `h1` on every page;<br>• local avatars;<br>• a helpful My work state;<br>• the axe sweep (both widths, both themes) added to CI as a gate;<br>• a keyboard pass. | U-01, U-02, U-03, A-01 to A-06 |
| **EA-7** Business rules and performance | • Per-company holiday calendar with the South African national set bundled;<br>• business-local "today" everywhere, plus a non-UTC test class;<br>• a one-admin leave override with an audited reason, and revoking approved leave;<br>• roster clashes flagged on approval;<br>• a leave range cap;<br>• the Insights month fix;<br>• pagination on the history lists. | F-05, F-06, F-09, F-10, F-11, F-13, P-02 |
| **EA-8** Quality, CI and governance | • PHPStan to zero (no baseline) and Pint, both in CI;<br>• `composer audit` and `npm audit`, plus a PR build;<br>• `permissions:` blocks and SHA-pinned actions;<br>• `dependabot.yml`;<br>• `security.txt` and `SECURITY.md`;<br>• production-safe `.env.example`;<br>• unused packages and dead code removed;<br>• tests for the 51 unreached routes;<br>• README, wiki, `deployment.md` and `operations.md` rewritten to match the code. | Q-01 to Q-07, O-02, O-06, O-08, O-09, S-05 |
| **EA-9** Independent re-score | Three fresh reviewers who did not do the fixes score `main` against the brief. Their findings are fixed. `EA_FINAL_REPORT.md` gives initial and final scores per area with evidence, and the owner's open list | Phase 12 and 13 |

## 5. Owner items (listed, not done)

1. **Merge and deploy go-ahead** for each phase. EA-1 closes a Critical that is live in production today.
2. **Mail:** confirm the host's `MAIL_MAILER`, or approve the `mail-config` copy of InfoDot's `MAIL_*` plus one test send (E-01).
3. **Dot.Notify:** confirm `NOTIFY_INGEST_URL` and `NOTIFY_INGEST_SECRET` on the host, and which companies have HR events switched on (E-04).
4. **SSO:** confirm `DOTSSO_ENABLED=true` in the host `.env` (S-03). Say whether InfoDot can send a signed membership-change webhook (T-01).
5. **Retention:** decide whether `hr:purge-expired` and `hr:retention` join the essential cron list (D-03).
6. **Privacy notice:** approve the rewritten wording, and confirm the responsible party's legal name ("BluePin Inc" today) (D-01).
7. **Backups:** an off-host copy target, and a restore drill (O-01).
8. **Repository settings:** required status checks on `main` (O-03); turn on Dependabot alerts and security updates (O-04).
9. **DNS:** DMARC `rua`, then quarantine (E-05).
10. **Host housekeeping:** move or delete `.env.bak-secrets` and `.env.before-dotsso.*` out of the app folder (O-10). Set `LOG_STACK=daily` and `LOG_LEVEL=info` (O-11).
11. **Manual screen-reader pass** after EA-6.
