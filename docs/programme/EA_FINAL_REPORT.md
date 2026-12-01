# Enterprise readiness audit: final report (Dot.HR)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md`, phases 12 and 13. Baseline: `EA_ENTERPRISE_AUDIT.md`, main `4891d74`,
2026-12-01.

**What was re-scored:** `main` at `2e6aa6a`, after EA-1 to EA-8. Production ran that commit from deploy run 46716911434.

**How:** three independent reviewers who had done none of the remediation re-scored the brief's eight areas. They worked from
the code, the full suite, PHPStan and the audits, and probe tests of every High from the baseline. They added a keyboard walk
and the axe sweep at two widths in both themes, live checks of the site, and the deploy logs.

**EA-9** (this PR) then fixed what they found. Those fixes were tested, but were not re-scored independently, so the score
below is the reviewers' score at `2e6aa6a`.

## 1. Executive summary

| | Baseline | Independent re-score |
| --- | ---: | ---: |
| **Weighted total** | **6.3** | **7.9** |
| Open Critical | 1 (S-01) | 0 |
| Open High | 9 | 3 at re-score (2 need the owner, 1 fixed in EA-9) |

- **Fixed and verified:** the open Critical (S-01, a member taking over another employee's record through account linking) and
  every High that could be fixed in code.
- **Production:**
  - SQLite is tuned and measured: 40 of 40 concurrent leave requests stored, against 16 of 40 before.
  - Deploys ship exactly the tested commit, with a checked database restore point.
  - CI gates every release on the tests, PHPStan at zero, Pint, the dependency audits and an axe-core accessibility sweep
    (180 of 180 page states clean).

**The target of 9.5 is not claimed.** Two Highs need the owner:
- the live privacy notice is still the wrong one (D-01; the rewrite is PR #70, waiting for approval of its wording);
- production mail is the `log` mailer, so invitations and InfoDot account-claim codes are not delivered (E-01; the tool to fix
  it, `mail-config.yml`, is shipped but not run).

The reviewers also found one new High, an administrator's export route that skipped the InfoDot membership check (NEW-1). It is
fixed in EA-9 with a regression test.

## 2. Scorecard

| Area | Weight | Initial | Final (independent) | Basis of the final score |
| --- | ---: | ---: | ---: | --- |
| Security and data protection | 20% | 5.5 | **7.0** | **Fixed and verified with PoCs:** S-01, S-02, S-03, T-02, T-03, T-04 and D-02. No cross-company IDOR found.<br>**Capped by:**<br>• D-01, still live;<br>• NEW-1;<br>• owners only partly covered by the InfoDot membership sync (NEW-2, NEW-3).<br>NEW-1, NEW-2(a) and NEW-3 are fixed in EA-9. |
| Functional correctness and regression stability | 15% | 6.5 | **8.3** | All three functional Highs reproduced independently and fixed (F-01, F-02, F-03). Compare-and-set is consistent across state changes.<br>**Lost on:**<br>• N-1, a removed leaver dropping out of payroll;<br>• the remaining UTC "today" places;<br>• untested POST routes.<br>All three are fixed in EA-9. |
| UX/UI quality and usability | 15% | 7.0 | **8.5** | The settings, legal, My work and notification pages sit in The Register in both themes and at both widths.<br>**Lost on:** Jetstream stock copy left on the settings pages, and small date and border inconsistencies. |
| Accessibility | 10% | 6.5 | **8.8** | The CI gate passed 180 of 180. The keyboard walk found a visible focus ring everywhere; menus and modals trap and return focus.<br>**Lost on:**<br>• no screen-reader pass;<br>• one role only in the sweep;<br>• unnamed dialogs and the notification heading order (both fixed in EA-9). |
| Email and notification reliability | 10% | 5.5 | **6.5** | The in-app side is strong: the bell opens items, a notifications page with paging, leave-outcome notices, preferences, safe invitations.<br>**Capped by:**<br>• production mail is `log` (E-01, owner);<br>• Dot.Notify wiring is unconfirmed (E-04, owner);<br>• DMARC is `p=none` (E-05, owner DNS). |
| Performance and scalability | 10% | 6.5 | **8.0** | SQLite tuning measured: 480 of 480 concurrent transactions succeeded, against 39 of 480 with the old settings. No N+1 queries. The InfoDot membership check is bounded by a cache.<br>**Lost on:**<br>• no page-latency baseline on the production engine;<br>• the unbounded training-budget read (fixed in EA-9). |
| Code quality and architecture | 10% | 7.0 | **8.2** | PHPStan level 5 at zero, with no baseline or ignores. Pint and both audits gate CI. Unused packages removed.<br>**Lost on:** README claims (fixed in EA-9) and a shallow route smoke test. |
| Infrastructure and operational reliability | 10% | 6.0 | **7.8** | Tested-SHA deploys, a VACUUM INTO restore point checked with `integrity_check`, CI gates, the `/ready` queue check, `security.txt`.<br>**Lost on owner items:**<br>• no required checks on `main`;<br>• Dependabot alerts off;<br>• no off-host backup, and documents not in the backup;<br>• secret files in the app folder. |
| **Weighted total** | 100% | **6.3** | **7.9** | |

## 3. What each phase shipped (all merged on green CI, deployed after a verified `backups.yml` run)

| Phase | PR | Live commit | Main fixes |
| --- | --- | --- | --- |
| EA-0 | #66 | (docs) | Baseline report and plan |
| EA-1 Identity and access | #67 | d33137e | S-01: email verification follows the address; changes are locked under SSO; links are audited.<br>T-01: InfoDot membership checked at sign-in and on each request.<br>T-02: InfoDot companies managed in InfoDot only.<br>T-03: hiring managers scoped to their roles.<br>T-04: only InfoDot companies recruit.<br>S-03: local credentials off under SSO.<br>S-04: legacy sessions included in global sign-out.<br>S-06: framework updates. |
| EA-2 Data integrity | #68 | 21e9d49 | D-02: company records can't be deleted.<br>F-01: removed employees no longer break pages.<br>F-03: removed employees no longer block payroll.<br>F-02: timesheets recomputed on approval.<br>F-07: compare-and-set state changes.<br>F-12: partial unique indexes.<br>T-05 to T-07. |
| EA-3 POPIA | #69 | 510b2d7 | Retention:<br>• terminated staff expire;<br>• anyone held by a case is kept;<br>• stored files are deleted with their records, plus an orphan-file sweep;<br>• audit-log IPs are cleared after a year.<br>Erasure: self-service and an operator command.<br>Encryption: recruiters' notes, interview feedback and offer terms.<br>Email: neutral titles.<br>`/ready` shows paused retention. |
| EA-3b | #70 | **open, owner** | Privacy notice rewritten from the data register |
| EA-4 Database and operations | #71 | 5784044 | SQLite: WAL, busy timeout, IMMEDIATE transactions (measured).<br>Deploys: tested SHA only, a VACUUM INTO restore point, preflight.<br>`/ready` queue check; worker timeout below `retry_after`; CI concurrency fix. |
| EA-5 Communication | #72 | 1b5e601 | `mail-config.yml`.<br>The bell opens items; `/notifications` page; email preferences.<br>Leave-outcome notice; safe invitations; claim-first reminders. |
| EA-6 UX and accessibility | #73 | 0d72342 | Jetstream pages in The Register.<br>Contrast; no nested interactive controls; focusable tables; page titles and headings.<br>Local avatars; My work for unlinked people.<br>Axe gate in CI. |
| EA-7 Business rules and performance | #74 | 7b0a9b8 | South African public holidays; business-local dates.<br>Revoking approved leave; roster-clash warning; leave range cap.<br>Paged history lists; Register pager. |
| EA-8 Quality, CI and governance | #75 | 2e6aa6a | PHPStan 71 to 0.<br>CI quality job; Dependabot; SECURITY.md and `security.txt`.<br>Safe `.env.example`; tighter CSP and HSTS.<br>Docs rewritten; route smoke test. |
| EA-9 Re-score fixes | this PR | (on merge) | NEW-1: the HR export goes through the membership check.<br>NEW-3: a "not a member" answer from InfoDot is confirmed before anything changes, with access blocked meanwhile.<br>NEW-2(a): an owner with no successor is shut out.<br>N-1: payroll keeps leavers.<br>F-10: remaining UTC dates moved to business time.<br>Atomic purge; transactional corrections; Dependabot grouping; runtime-only audit gate; dialog names; docs. |

## 4. Outstanding issues and risks (after EA-9)

| ID | Sev | Status | What remains |
| --- | --- | --- | --- |
| D-01 | High | **Owner** | Approve and merge PR #70. The live notice is materially wrong (POPIA s18). |
| E-01 | High | **Owner** | Production `MAIL_MAILER=log` (the deploy preflight prints it). Run `mail-config.yml` with `copy`, then `test`. |
| NEW-2(b)(c) | Medium | Open | (b) An owner demoted (not removed) in InfoDot stays the local owner when no admin is confirmed.<br>(c) A company deleted in InfoDot answers 404, which counts as "unknown", so access continues.<br>Fix (c) once InfoDot says what a deleted company returns. |
| D-03 | Medium | **Owner decision** | Retention is paused by the essential-only cron order (`/ready` shows it). Either add the retention jobs to the essential list, or accept the pause. |
| E-04 | Medium | **Owner** | Confirm the `NOTIFY_INGEST_*` settings on the host, and which companies have HR events switched on in Dot.Notify. |
| E-05 | Medium | **Owner (DNS)** | DMARC `p=none` with no `rua`; SPF `~all`. |
| O-01 | Medium | **Owner** | Off-host copy of the backups. Uploaded documents and invoices are not in `backups.yml` (`uploads=none`). Run a restore drill. |
| O-03, O-04 | Medium | **Owner** | Required status checks on `main` (`tests`, `quality`, `a11y`). Dependabot alerts and security updates are off. |
| F-06 | Low | **Owner decision** | In a business with one HR administrator, nobody can decide that administrator's own leave (separation of duties is kept on purpose). |
| F-09 | Low | Open | The holiday calendar is per platform, not per company. |
| M-01 | Low | Open | No page-latency figure measured on the production engine. |
| O-10, O-11 | Low | **Owner** | Remove `.env.bak*` and `.htaccess.guard-disabled` from the app folder (they end up in every rollback tar). Set `LOG_LEVEL=info` and `LOG_STACK=daily` on the host. |
| D-02 residual | Low | Open | HR foreign keys still cascade at the database level. No code path can delete such a team, but a raw delete still would. |
| NEW-4, NEW-5 | Low | Open | A person removed from a company that is not their current one is noticed only when they switch to it. Self-service erasure is confirmed by typing your own email, with no fresh InfoDot sign-in. |
| A11y | Low | **Owner** | A manual screen-reader pass; the sweep covers the HR-admin role only. |

## 5. Tests performed

- **PHPUnit:** 845 tests, 844 pass, 1 skipped (registration is off by design). The suite runs on every PR, and on every
  deploy as its gate.
- **CI gates:**
  - PHPStan level 5: 0 errors;
  - Pint;
  - `composer validate --strict`;
  - `composer audit` (runtime);
  - `npm audit` (runtime);
  - axe-core over 45 pages × 1440 and 390 px × light and dark (180 states clean).
- **Measured:** SQLite contention (`EA4_MEASUREMENT.md`), and an independent probe that reached 480 of 480 transactions.
- **Independent probes:**
  - 9 security PoCs: identity linking, invitations, deletion, the membership sync;
  - functional probes: removed employees, timesheets, payroll, offers, swaps, the purge rules;
  - a keyboard walk, plus 44 screenshots reviewed.
- **Live, after every deploy:**
  - `/up` 200;
  - `/login` 302 to `/sso/login`;
  - `/ready` 200 with every check ok;
  - the security headers;
  - `security.txt`.

## 6. Ongoing maintenance

- **Every release:**
  1. `backups.yml` run, then verify.
  2. Check that no other Dot deploy is running.
  3. `deploy.yml --ref main -f confirm=deploy`.
  4. Read the preflight line and the restore-point line.
  5. Check `/ready` from outside.
- **Weekly:** review Dependabot's grouped minor and patch PRs (majors are planned work, not automatic).
- **Quarterly:**
  - a restore drill (`docs/operations.md` §5);
  - re-run the a11y sweep for the manager and employee roles;
  - re-score against the brief.
- **When the essential-only cron order is lifted:**
  1. Run the retention jobs once with `--dry-run`.
  2. Then enable them.
  3. Watch the `queue.failed` count on `/ready`.
