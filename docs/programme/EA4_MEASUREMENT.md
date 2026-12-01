# EA-4 measurement: SQLite under concurrent writes (Dot.HR)

Audit findings P-01 (untuned production SQLite) and M-01 (no figure for the production engine).
Measured 2026-12-01 on a local, production-like copy, not on the shared host (load-testing the shared host is not allowed).

## Set-up

| Item | Value |
| --- | --- |
| Engine | A SQLite file (not `:memory:`), migrated by `php artisan migrate` |
| Data | 1 business, 300 employees, 2,000 approved leave requests |
| Load | 8 PHP worker processes at the same time. Each submits a one-day leave request for the **same 40 employees** on the **same future day**, through `App\Actions\Hr\SubmitLeaveRequest`, the action the leave form uses |
| Correct result | Exactly 40 requests. All other attempts are refused as overlaps, and none fail with a database error |

## Results

| Settings | Requests created | Refused as overlap | "database is locked" | Other errors |
| --- | ---: | ---: | ---: | ---: |
| **Before:** rollback journal, `synchronous=FULL`, `DEFERRED`, no wait for the lock | **16 of 40** | 15 | 2 | 47 |
| **After (EA-4):** WAL, `synchronous=NORMAL`, `IMMEDIATE`, `busy_timeout=5000` | **40 of 40** | 280 | **0** | **0** |

**Before.** A lock error left the connection inside a broken transaction. Every later write in that worker then failed with "cannot start a transaction within a transaction", so 24 employees never got their request recorded.

**After.** The slowest worker took 6.0 s for 40 attempts on a heavily loaded machine (load average about 40).

`lockForUpdate()` does nothing on SQLite. With `IMMEDIATE`, every transaction takes the write lock when it begins. The leave engine's read-check-write sequences, and EA-2's compare-and-set state changes, then run one at a time instead of failing halfway through.

## Not measured

Page response times were attempted with 4 server workers and 8 concurrent clients. The local server dropped connections because the machine was saturated by other work (load average 40 to 60), so no page figure is recorded here. The EA-9 re-score should take it again on a quiet machine.

## Regression test

`tests/Feature/Ea4OperationsTest.php` covers:
- the production pragmas on a real file;
- the guarantee that a second writer cannot begin while an `IMMEDIATE` transaction is open.
