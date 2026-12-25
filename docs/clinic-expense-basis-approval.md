# Owner acceptance of missing historical expense evidence

Follow-up to b90c42a9ec4889554093fca0fa184cbc6ee2b199.
Keep CLINIC_INCREMENTAL_COMPENSATION=false.

## Investigation

There is no salary-settlement lifecycle that consumes DirectExpense rows.
DirectExpenseService::delete permanently deletes a row. The visit form's
relationship repeater also permits removal. DirectExpense has no soft-delete or
historical mutation audit. Its foreign key cascades on procedure deletion.
Existing surviving procedure IDs and an empty current expense query cannot
distinguish deletion, an intentional correction, detachment or missing import.
No production data was accessed, so the specific historical cause remains unknown.
The confirmed settlement snapshot survives independently and is not evidence that
the original expense was zero.

## Implementation

A new additive audit table records the approving active Owner, reason, exact
minor-unit amount, source settlement item, procedure, original evidence and hash.
Approval accepts only missing current rows (in any currency), an exact expected
historical total and a calculation with no other unresolved review reasons.
The service revalidates under the same doctor/visit/procedure lock order as payouts.
Repeated approval of unchanged active evidence is idempotent.

The calculator uses an approval only for its exact procedure, currency, doctor,
historical source snapshot and recorded amount. It never restores DirectExpense
or creates Finance transactions. The historical cost remains in the cumulative
basis, including after subsequent incremental settlements. Other conflicts retain
their existing protections. The read-only inspector includes accepted approval IDs.

Expense save/delete operations invalidate existing approvals before mutation,
recording actor, time, operation and original/current expense values. An abandoned
or failed mutation can conservatively invalidate approval; it does not alter its
original evidence. Explicit positive corrections are never overridden. Removing
a correction later does not revive the previous approval: a fresh explicit Owner
acceptance is required. Source changes also fail the evidence fingerprint.
Direct SQL changes bypass application audit hooks and are not a supported
correction workflow.

## Migration and future operator workflow

New migration:
`2026_12_25_180000_create_clinic_expense_basis_approvals.php`.
This empty audit table is necessary for durable authorization and attribution
across requests, sessions and deployments. Previously deployed migrations are
unchanged. No backfill, restoration, payment or feature activation is performed.
The migration was applied only to the guarded disposable synthetic test database.

After a separately authorized release and migration, the Owner-approved basis for
Visit #1111 can be recorded through the following audited command. Substitute the
actual active Owner user ID; a doctor ID is not an Owner user ID.

```bash
php artisan config:show clinic_compensation
php artisan clinic-compensation:inspect --visit=1111
php artisan clinic-compensation:approve-expense-basis 1111 \
  --owner=ACTUAL_OWNER_USER_ID --expected-expense=4200 \
  --reason="Owner confirms the legitimate 4200 GEL implant expense was covered by the first 5000 GEL receipt; accept the confirmed settlement evidence without recreating an expense." \
  --confirm
php artisan clinic-compensation:inspect --visit=1111
```

The approval command writes only the new approval audit, not historical financial
records. It does not enable the application feature or issue compensation.
The inspect commands are read-only. For the supplied confirmed evidence, after
approval they report no review flags and 3359.99 GEL payable per party:
11720 - 4200 = 7520; 7520/2 = 3760; 3760 - 400.01 = 3359.99.
Historical allocations of 400.01 remain unchanged. The Owner's approval in the
conversation has not been applied to production: there was no production access.

## Focused validation

`tests/Support/expense-basis-approval-postgres.php` uses the existing guarded
synthetic PostgreSQL fixtures. Tests cover missing rows remaining blocked before
approval, exact approved basis and residuals, unchanged historical records and
financial movements, idempotency, audit attribution, wrong amounts, restricted
actors, explicit expense corrections/invalidation, renewed approval after deletion
and subsequent receipts/settlements without repeated expense deduction.
No unrelated audit or previously completed regression suite was repeated.
All four focused PostgreSQL scenarios passed. The feature configuration remains
unchanged and disabled. No production approval, migration or financial operation
was executed.
