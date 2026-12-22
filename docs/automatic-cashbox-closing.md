# Automatic cash register closing

Status: implemented and validated; production deployment pending. No application or production database was migrated. Automation defaults to disabled. See [combined release instructions](cash-clinical-release.md).

## Business behavior

`cashbox:close-due` checks the Asia/Tbilisi business clock. At 23:59 the current day becomes due; before then only previous days are due. The fixed earliest eligible date is **2026-12-22**. An every-minute Laravel schedule recovers eligible missed dates in order, including empty days. Already closed dates are skipped. Pending pre-activation operational days stop processing and must be closed manually by the Owner. No earlier date is automatically closed or rewritten.

The command calls the existing `CashboxManager::close()` with calculated GEL/USD cash and zero carry-forward. Existing accumulated cash derives from closing cash minus carry-forward; no closing withdrawal or financial category is inserted. Actual cash-withdrawal transactions and their totals remain separate. A later Cash Addition consumes accumulated cash and increases the drawer opening. Existing additions survive an earlier day's closing.

The existing `automatically_closed` flag identifies these records as **ავტომატური დახურვა / Automatic closing**. A manually closed day's real counted cash is authoritative for its retained cash; a theoretical ledger shortage does not create extra accumulated physical cash. This affects the derived available-cash display for discrepant manual closings; it does not rewrite their stored counts or discrepancies. Legacy rows without a count retain their existing ledger fallback.

## Owner corrections

Existing Finance original-record editing and visit payment correction/void actions accept a correction reason and explicit manual-closing review. Closed-day corrections require an active Owner and run in the same transaction as source validation, payment split replacement, mirrors, closing reconciliation, solvency validation and immutable audit snapshots. Normal open-day workflows remain available without a closed-day review.

* Automatic days: recompute expected and calculated actual balances; keep zero carry-forward. Accumulated cash changes through the existing derived pool. No compensating withdrawal is created.
* Manual days: never replace physical counts or chosen carry-forward during transaction reconciliation. A pre-existing nonzero discrepancy, a newly created/changed discrepancy or a carry-forward change requires explicit Owner acknowledgement. Original counts, expected figures and discrepancies remain in before/after audit evidence.
* Legacy pre-activation rows can already have `automatically_closed=true` from the older import migration. These are **not** treated as new calculated closings: unknown physical counts remain null. Corrections require Owner review; only an explicit Owner count correction can supply a real count, with the original null value retained in the audit.
* Click a closed date in the existing cash history to select it. Owner-only **Review / correct closing** supports explicitly correcting a count, carry or note with a reason and acknowledgement. Automatic counts remain derived. Carry changes update only openings dependent on that closing, preserving Cash Addition allocations and explicit opening anchors; dependent automatic closings are recalculated. Dependent manual closings require the same explicit review.
* Negative balances, carry exceeding counted cash, invalidated source transfers and insufficient accumulated cash for existing additions/withdrawals block and roll back the whole correction. No unrelated movement is removed. Existing payment voiding remains an audited soft delete.

`CashboxWorkflow` uses a PostgreSQL transaction advisory lock shared by manual/scheduled closing, cash posting, additions, transfers and corrections. Closing rows are also locked and rechecked. Scheduler overlap protection is additional; safety does not depend on cache locks or a single server. SQLite is supported only for isolated tests; PostgreSQL is required for production.

If a missed day would change a later manual closing's inherited carry, automatic catch-up stops for Owner review. It also stops when legacy opening chronology cannot prove which balance was inherited. It never guesses an allocation, changes a manual count or skips a failed date to close later ones.

Operational logs contain business dates and exception classes only, without amounts, SQL or transaction descriptions. Owner-only audit details contain the authorized before/after evidence, reason, timestamp and user attribution.

## Migration

`database/migrations/2026_12_22_120000_create_cashbox_closing_audits.php` creates only the append-only closing audit table. No financial records are backfilled or changed. Run it before releasing application code that writes closing/addition audits. The existing automatic-closing flag is reused. The migration refuses rollback once audit evidence exists.

## Production activation (instructions only)

1. Keep `CASHBOX_AUTOMATIC_CLOSING_ENABLED=false` during release and migration. Use the normal reviewed release procedure; do not run migrations from this local workspace against production.
2. From the production application directory, apply the additive migration:

   ```sh
   php artisan migrate --path=database/migrations/2026_12_22_120000_create_cashbox_closing_audits.php --force
   ```

3. Owner manually closes outstanding operational days through **2026-12-21**, reviews unresolved discrepancies and confirms existing Cash Addition allocations. No automatic reconciliation runs as a deployment step.
4. Set `CASHBOX_AUTOMATIC_CLOSING_ENABLED=true` in the production environment and refresh cached configuration:

   ```sh
   php artisan config:cache
   php artisan schedule:list
   ```

5. Reuse the existing once-per-minute `schedule:run` cron. Do **not** add another entry if it already exists. If absent, install the following as the application's service user, replacing `/absolute/path/to/renome-clinic` with the deployed release path:

   ```cron
   * * * * * cd /absolute/path/to/renome-clinic && umask 077 && php artisan schedule:run >> storage/logs/scheduler.log 2>&1
   ```

   The real production path and current crontab were not accessed. Use the production PHP executable in cron if `php` is not on the service user's PATH. No queue worker or separate cron task is needed.

6. First eligible closing: **2026-12-22 23:59 Asia/Tbilisi (19:59 UTC)**. Late activation catches up from that date automatically at the next scheduler tick. Check sanitized logs and closing audit history; any failure requires Owner review before retry. A manual `php artisan cashbox:close-due` is a **write operation**, not a diagnostic or dry run.

Disable safely by setting `CASHBOX_AUTOMATIC_CLOSING_ENABLED=false` and running `php artisan config:cache`. This leaves manual closing and authorized corrections available and does not reverse existing records. Keep the audit table and compatible correction code; do not roll back accounting evidence or restore old counts automatically.

## Focused validation

Synthetic SQLite tests cover system-balance/zero-carry closing, GEL/USD reserves and additions, manual skips, activation/minute/midnight boundaries, missed and empty dates, failure logging, stale manual attempts, increases/decreases, corrections moved across dates, manual discrepancy review, carry propagation, independent opening anchors, immutable evidence, atomic rollback, Owner authorization and the rendered correction actions. Existing relevant cash allocation, withdrawal, transfer and payment correction tests are also exercised.

`tests/Support/cashbox-closing-postgres.php` uses a newly created dedicated local PostgreSQL database, verifies its exact cluster directory, and starts two independent PHP processes behind a barrier. It tests scheduled/scheduled, manual/scheduled, correction/scheduled and posting/scheduled races against the real application services. It refuses application or production databases. Run only with an empty `renome_cashbox_closing_test` database in the owned localhost:55462 cluster and `CASHBOX_DISPOSABLE_PG=yes`. The temporary server is stopped after validation; production is never contacted.

Result: **49 distinct focused regression tests passed**, plus **4 real PostgreSQL concurrency scenarios**. Failures found during implementation were corrected and only the affected tests were rerun. Synthetic legacy allocation fixtures now specify the cash actually counted, rather than assuming a recorded shortage creates available accumulated cash. Closing and Cash Addition were also verified to leave accounting profit totals and total physical cash unchanged.

Remaining production verification: review/apply the migration, verify the actual cron service user/path/PHP and clock, complete pre-activation Owner review, then verify the first scheduled closure and sanitized logs. None of these production steps has been performed.
