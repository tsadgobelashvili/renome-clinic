# Incremental Clinic doctor compensation

Prepared against published commit `97dc9d230f5be32a28a7480538ef7e6daa4a9556`.
Implementation is disabled by default (`CLINIC_INCREMENTAL_COMPENSATION=false`).
For the follow-up legacy Owner Split proof, expense reconciliation and rounding
corrections, see [the compatibility report](clinic-legacy-owner-compensation.md).
No production data was used. No payouts or historical backfills run on deployment.

## Calculation and historical evidence

Ordinary Clinic treatment compensation uses the existing authoritative cumulative
receipt/expense allocation calculation, separately for every eligible procedure.
Its category-specific percentage is retained. For each procedure:

```text
unpaid entitlement = max(0, cumulative eligible compensation - confirmed allocations)
```

Receipt cutoffs use actual eligible payment dates through the selected period end
(never a future receipt). Unpaid amounts from earlier receipt periods are carried
forward and displayed separately from the selected period's additional entitlement.
All confirmed allocations are deducted, even when reviewing an earlier period, so
overlapping period selections cannot create a second payable obligation.

Expenses participate in the cumulative calculation once; subsequent settlements
record changes in receipts, expense basis and compensation rather than charging
the same expense again. The existing exact minor-unit allocation and canonical
Owner Split rounding are reused. The applicable procedure policy is recorded in
each new allocation. No effective-dated rate policy was introduced.

The original unique `salary_settlement_items.visit_treatment_case_id` constraint
remains intact. New incremental items reference `incremental_procedure_id`; an
append-only allocation records the cumulative target, allocated amount, receipt
cutoff, policy, cumulative basis and counterpart allocation. The existing salary
settlement remains the payout evidence and retains its creator and financial links.
Original settlements and receipt/cash records are not updated by the calculator.

Complete legacy snapshots offset subsequent compensation without being backfilled
or rewritten. Missing evidence, identity/currency conflicts, incompatible rates,
unproved legacy Owner Split evidence, changed eligibility or
a recalculated entitlement below confirmed allocations are flagged for Owner
review and withheld. There is no new override that fabricates missing history,
silently reinterprets it, claws back money, or changes a historical payout.
Resolve flagged evidence through an explicitly authorized accounting review before
attempting another settlement.

Israeli work-based percentages, fixed per-visit compensation, full-discount
approvals and existing rounding closures retain their existing policies. Later
receipts cannot repay an already settled work-based or fixed entitlement.
The compact Clinic overview excludes soft-deleted receipts, as do details and
settlement validation.

## Concurrency and existing accounting controls

Only an existing, explicit salary finalization writes allocations. It locks the
doctor/Owner identities, candidate visits, procedures, expenses, catalog rules and
payments, recalculates under those locks, and writes the settlement, allocation and
existing financial postings in one transaction. Unique allocation claims provide
an additional duplicate guard. Failed financial posting rolls back the allocation.
Payroll cycles validate the same source procedure IDs and approved visits.

Existing receipt corrections, cancellation restrictions, advances, currency
handling and cash posting are retained. A closed cashier day is not reopened:
the existing held-cash payroll policy remains applicable, while its original
cashier records remain untouched. Automatic cash closing and its configuration
are unchanged.

## Reproduced example

Synthetic fixture: gross 14,650 GEL, 20% discount, net 11,720 GEL, no expenses,
one eligible procedure at 40%.

| Receipt | Cumulative eligible compensation | Previously allocated | Additional compensation |
| --- | ---: | ---: | ---: |
| Nov 27: 5,000 GEL | 2,000 GEL | 0 | 2,000 GEL |
| Dec 21: 6,720 GEL | 4,688 GEL | 2,000 GEL | 2,688 GEL |

The separate Dec 21 receipt of 440 GEL contributes 176 GEL at the same fixture
rate, giving 2,864 GEL additional compensation. Before the fix the originally
settled procedure was excluded entirely, leaving only 176 GEL discoverable.
These illustrative rates and zero expenses describe synthetic fixtures only.

## Focused PostgreSQL validation

`tests/Support/incremental-compensation-postgres.php` uses a disposable,
loopback-only PostgreSQL cluster, its own application key, no deployment .env,
disabled outbound HTTP, transactional fixtures and real settlement services.
The bootstrap refuses any database other than the owned test cluster.
The two-process barrier scenario checks real concurrent PostgreSQL payouts.
The final focused run passed 20 scenarios: the reported case; multi-period and
currency cutoffs; mixed procedure rates and expenses; expense/discount corrections;
deleted and corrected receipts; complete and incomplete legacy evidence; rate and
policy conflicts; Israeli/fixed rules; Owner Split and minor-unit rounding;
rounding closures; forged selections; Owner-only cycle finalization; cash funding
rollback and held-cash behavior; and the two-process payout race.

For this Windows development worktree the cluster was initialized with:

```powershell
$taskPg = Join-Path (Get-Location) 'storage/framework/testing/compensation-pg'
New-Item -ItemType Directory -Force $taskPg
& 'C:/Program Files/PostgreSQL/18/bin/initdb.exe' -D "$taskPg/data" -U codex_incremental --auth-local=trust --auth-host=trust --encoding=UTF8
& 'C:/Program Files/PostgreSQL/18/bin/pg_ctl.exe' -D "$taskPg/data" -l "$taskPg/server.log" -o "-h 127.0.0.1 -p 55474 -c max_connections=20 -c shared_buffers=32MB" start
& 'C:/Program Files/PostgreSQL/18/bin/createdb.exe' -h 127.0.0.1 -p 55474 -U codex_incremental renome_incremental_test
$env:CLINIC_COMPENSATION_DISPOSABLE_PG = 'yes'
& 'C:/Users/x/.config/herd/bin/php84/php.exe' tests/Support/incremental-compensation-postgres.php setup
& 'C:/Users/x/.config/herd/bin/php84/php.exe' tests/Support/incremental-compensation-postgres.php run
& 'C:/Program Files/PostgreSQL/18/bin/pg_ctl.exe' -D "$taskPg/data" stop -m fast
```

Initialize only a fresh task-owned directory. Setup refuses an existing migrations
table. Never point these commands at an application or production database.
The race fixture is retained solely inside the disposable test database.

## Safe deployment requirements (not executed)

1. Take the normal verified database backup and arrange a brief pause in salary
   finalizations while releasing code and applying the additive migration:
   `2026_12_24_180000_create_clinic_compensation_allocations.php`.
2. Keep `CLINIC_INCREMENTAL_COMPENSATION=false` while applying the migration with
   `php artisan migrate --force` and rebuilding cached configuration with
   `php artisan config:cache`. The migration adds a nullable indexed reference
   and an empty allocation table; no historical amounts are changed.
3. Verify the release in staging with representative historical snapshots.
   With the feature enabled in staging, have the Owner review flagged incomplete
   or conflicting legacy evidence and compare procedure/category rates, receipts,
   expense allocation, residuals and Owner Split counterpart amounts.
4. After Owner approval, set `CLINIC_INCREMENTAL_COMPENSATION=true` in the
   production environment, run `php artisan config:cache`, and restart long-lived
   application workers through the existing release process. No scheduler or
   automatic payout task is added.
5. Before the first explicit payout, review its detailed calculation and financial
   funding in the existing Owner workflow. Flagged cases remain blocked; no
   automated historical repair is provided.

Safe disable: pause new salary finalizations, set
`CLINIC_INCREMENTAL_COMPENSATION=false`, rebuild the configuration cache and
restart long-lived workers. Keep this release's ledger-aware code and migration:
already allocated procedures remain excluded from the old settlement path.
Do not roll back to pre-ledger code after allocations exist. Do not delete the
ledger or run migration rollback; immutable financial evidence requires a forward
correction. Automatic cash closing has its own unchanged feature switch.

## Exact production commands (not executed)

From the deployed application root, define this helper once. It changes only the
compensation flag, preserving other settings including automatic cash closing:

```bash
set_clinic_compensation() {
python3 - "$1" <<'PY'
from pathlib import Path
import sys
value = sys.argv[1]
assert value in ("true", "false")
p = Path(".env")
lines = [s for s in p.read_text().splitlines() if not s.startswith("CLINIC_INCREMENTAL_COMPENSATION=")]
p.write_text("\n".join(lines) + "\nCLINIC_INCREMENTAL_COMPENSATION=" + value + "\n")
PY
}
set_clinic_compensation false
php artisan config:cache
php artisan migrate:status
php artisan migrate --force --path=database/migrations/2026_12_24_180000_create_clinic_compensation_allocations.php
php artisan migrate:status --path=database/migrations/2026_12_24_180000_create_clinic_compensation_allocations.php
php artisan config:show clinic_compensation
php artisan clinic-compensation:inspect --visit=1111
php artisan clinic-compensation:inspect
```

Inspection requires the migration, but no activation. It enables calculation only
in its own process, in a PostgreSQL repeatable-read READ ONLY transaction that is
rolled back. It calls no settlement or financial posting service. Output contains
IDs, dates, rates, cumulative entitlement, confirmed allocations, unpaid residuals
and review reasons, without patient names. Blocked cases show zero payable plus
review reasons, not a zero-debt certification. Fully settled visits are omitted;
empty output for #1111 can also mean missing/ineligible data. Large scans have a
60-second statement limit and may be run against a consistent staging copy.

After verified backup, staging comparison and explicit Owner review of historical
evidence, procedure rates and review flags, activate:

```bash
set_clinic_compensation true
php artisan config:cache
php artisan queue:restart
php artisan config:show clinic_compensation
php artisan clinic-compensation:inspect --visit=1111
```

Reload long-lived application servers through the existing release procedure;
for Octane use `php artisan octane:reload` if applicable. No scheduler change is
required. To deactivate, pause salary finalizations and run:

```bash
set_clinic_compensation false
php artisan config:cache
php artisan queue:restart
php artisan config:show clinic_compensation
```

Keep the migration and ledger-aware code, and reload long-lived servers as above.
Never roll back the ledger migration or return to pre-ledger settlement code.
Compatibility was checked against the original settlement schema and completed
legacy regression scenarios: historical rows acquire only a nullable reference;
existing uniqueness, amounts and snapshots remain unchanged, without backfills.
