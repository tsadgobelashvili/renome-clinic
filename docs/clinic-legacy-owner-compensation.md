# Legacy Clinic Owner Split compatibility and exact rounding

Follow-up to deployed commit f61b75b2468d4e268cb5a50f49cdcb139da9faa9.
The feature remains disabled by default. This change does not alter the deployed
migration, historical settlements, expense records, receipts or cash closing.
No new migration or automatic payout/reconciliation task is required.

## Causes and behavior

The original residual calculator unconditionally applied `legacy_policy_review`
when a legacy row belonged to an Owner Split identity or had an outgoing Owner
share. It could not establish a separate historical counterpart baseline.

`LegacyClinicOwnerEvidence` now checks the source header against all its recorded
normal compensation items and incoming obligations; target visit/procedure
membership; required procedure snapshots; the two distinct canonical Owner
identities; source/recipient status, group and currency; and the linked Owner
share. A settled share requires a confirmed matching recipient settlement whose
normal items and total incoming obligations reconcile to its header. A pending
share must have no recipient settlement and remains an existing unpaid
obligation. Both statuses offset new counterpart entitlement exactly once.
The check validates recognized canonical allocation or the demonstrable legacy
independent half-up calculation. It never invents a missing share or guesses an
unmapped Owner identity. Conflicts and missing evidence remain blocked.

The 5,860 GEL result came from the current-expense-only calculation: half of
11,720 with a zero expense basis. The enabled cumulative query already loads
settled procedures; it does not exclude their expense relation. However, the
old calculator did not compare missing current expense rows with historical
snapshots. The supplied evidence establishes 4,200 in the historical snapshot;
it does not establish why current matching rows are absent (deletion, currency
mismatch or another data correction). The read-only evidence command below
identifies their current values without accessing patient names.

The new calculator compares current expenses with legacy evidence. Missing
positive historical expenses are retained only as a marked, blocked calculation
preview. A positive current correction is never replaced with a historical value.
Conflicting legacy expenses require Owner review through the existing expense
workflow. The application does not restore or create expense rows itself.
After new allocations, the cumulative ledger basis also guards against covered
expenses disappearing. Positive authoritative current corrections continue to be
calculated, and entitlement below confirmed compensation remains blocked.

The exact historical rounding defect is independent half-up calculation:

| Item base | Independent 50% rounding |
| ---: | ---: |
| 764.51 | 382.26 |
| 35.49 | 17.75 |
| **800.00** | **400.01** |

The historical symmetric counterpart also records 400.01: 800.02 total against
800.00 distributable. These are confirmed accounting allocations; absence of
linked Finance/payout records is not evidence that no bank payment occurred.

New allocations calculate the aggregate entitlement using integer minor units
and exact rational intermediates, then distribute remainders deterministically
(fractional remainder, then item ID). Owner totals use the existing canonical
odd-tetri rule, summing exactly to the distributable total. Receipt/base
allocation, category percentages, compact totals, settlement totals, Israeli
fixed/percentage distribution and counterpart totals use the same exact helpers.
Existing work-based/fixed policies are not converted to receipt-based policies.
Salary history retains recorded values, rather than recomputing historical rows.

Growing receipts can move a one-tetri procedure remainder. With unchanged
recorded policy, revenue and expense basis and a nondecreasing cumulative base,
the new allocator distributes only the genuine aggregate residual, preserving
earlier immutable item allocations. It does not create a debt or pay the cent
again. Aggregate overallocations, genuine reductions and unproved changes still
require review. Allocation claims include the cumulative basis so legitimate
successive counterpart-only cents do not collide; concurrent identical claims
remain protected by existing locks and the unique claim constraint.

## Reproduced accounting result

| Per party | New mathematical entitlement | Confirmed historical allocation | Strict residual |
| --- | ---: | ---: | ---: |
| First receipt: 5,000 less 4,200 expenses | 400.00 | 400.01 | 0.00 |
| Final receipts: 11,720 less 4,200 expenses | 3,760.00 | 400.01 | 3,359.99 |

The second receipt generates 3,360.00 of mathematical entitlement per party.
The strict accounting residual is 3,359.99 per party because each historical
allocation already includes the extra cent. New residuals plus historical
allocations reconcile exactly: 400.01 + 3,359.99 = 3,760.00 per party.
No historical cent is erased, refunded, clawed back or automatically written off.
Existing Israeli rounding closures are unchanged and are not repurposed as a new
Clinic write-off policy. Any different historical reconciliation needs separate
explicit Owner authorization through an applicable accounting workflow.

Automatic eligibility for the strict residual additionally requires current
expense evidence to reconcile. If current expenses omit the implant expense,
the preview shows the correct historical basis and residual, but payable remains
zero until the Owner resolves the conflict. This avoids silently overriding an
intentional correction.

## Focused validation

Synthetic PostgreSQL validation uses the existing disposable cluster and guard:

```powershell
$env:CLINIC_COMPENSATION_DISPOSABLE_PG = 'yes'
& 'C:/Users/x/.config/herd/bin/php84/php.exe' tests/Support/legacy-owner-compensation-postgres.php
& 'C:/Users/x/.config/herd/bin/php84/php.exe' tests/Support/incremental-compensation-postgres.php affected
```

The new suite covers supplied mixed source/recipient headers, 400.01 legacy
allocations, expenses, pending/settled counterpart obligations, missing/conflicting
evidence, new 400.00 allocations, strict 3,359.99 residuals, repeated partial
settlements with moving remainders and deterministic fractional amounts.
The affected existing subset covers mixed percentages, receipt periods, discounts,
expenses, soft deletes/cancellations, currencies/FX, Israeli/fixed policies,
rounding closures, overview/detail/settlement agreement and a real two-process
PostgreSQL payout race. Unaffected navigation and cash-posting cases are skipped.

Final validation: all 12 new scenarios and 16 affected existing scenarios passed
(28 total), including the real two-process PostgreSQL race. Changed PHP files
passed syntax checks; affected Blade templates compiled successfully; the
read-only inspector passed its isolated smoke check. No production access or
migration execution was performed.

## Read-only production verification

These commands are provided for the Owner; they have not been run on production.
The current deployed version can inspect expense evidence with:

```bash
php artisan config:show clinic_compensation
php artisan tinker --execute='
DB::beginTransaction();
try {
    DB::statement("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY");
    DB::statement("SET LOCAL statement_timeout = '\''30s'\''");
    $visit = App\Models\Visit::withCancelled()->findOrFail(1111);
    echo json_encode([
        "visit_id" => $visit->id,
        "visit_currency" => $visit->currency,
        "current_expenses" => App\Models\DirectExpense::whereHas("visitTreatmentCase",
            fn ($q) => $q->where("visit_id", $visit->id)
        )->get(["id", "visit_treatment_case_id", "amount", "currency"]),
        "historical_expenses" => App\Models\SalarySettlementItem::where("visit_id", $visit->id)
            ->whereHas("settlement", fn ($q) => $q->where("status", "confirmed"))
            ->get(["id", "salary_settlement_id", "visit_treatment_case_id",
                "incremental_procedure_id", "expense_snapshot", "base_snapshot",
                "doctor_share", "salary_percentage_snapshot"])
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
} finally { DB::rollBack(); }
'
```

After a separately authorized release of this follow-up code (no activation):

```bash
php artisan config:show clinic_compensation
php artisan clinic-compensation:inspect --visit=1111
php artisan clinic-compensation:inspect
```

The enhanced inspector returns cumulative expense/distributable bases, both
entitlements and strict residuals, receipt-period mathematical entitlement,
validated historical Owner obligations and rounding difference, and expense
conflicts. Its temporary calculation flag is process-local; the database
transaction is READ ONLY and rolled back. The application flag must remain false.
