# Owner-approved salary rounding closure — isolated release

Baseline verified by `git fetch origin main`: `4ecec968b20338e0ec88da10f31f0b5775d15da6`. Implementation is isolated in `development/salary-rounding-closure`, under `storage/framework/testing/salary-rounding-worktree`. The Owner authorized preparing, committing and pushing this isolated release on 2026-12-14. Production deployment remains unauthorized. All 91 previously modified/untracked original-checkout files remain byte-for-byte unchanged, including Clinical Treatment History and its temporary Owner gate. This worktree contains no clinical module/migrations/Assistant changes.

## Existing accounting and resulting behavior

The older `IsraeliSalaryCarryService` stores USD carry in `israeli_salary_carry_entries`. The current allocation workflow uses `IsraeliSalaryPayoutCarry` and immutable `israeli_salary_payout_carry_entries`: a surplus creates GEL advance credit; short payment leaves an allocation settlement outstanding. `SalaryPayout.total_gel` is covered salary (including applied advances/deductions), while `actual_paid_gel` and allocation rows describe actual money. These are different values and remain distinct.

The new default-unchecked Owner checkbox **ხელფასის სრულად დახურვა** enables a reason field and a second confirmation displaying the exact signed GEL adjustment. Confirming freezes that displayed amount; the service rejects changes in amounts/rates/balances unless the exact new difference is confirmed again. Differences exceeding **10 GEL in either direction** show a large-difference warning and require an additional confirmation. Ten GEL is an explicit implementation threshold for extra confirmation, not a cap or automatic write-off policy; the Owner-approved 10 GEL warning threshold is preserved.

Without closure approval, all existing partial-payment/overpayment-credit behavior is unchanged. With approval, underpayment creates a positive non-cash settlement adjustment; overpayment creates a negative adjustment and suppresses only the new surplus credit that would otherwise be carried forward. Existing unrelated credit balances are not cleared. Actual money, original currency, exchange rate, earned salary and salary-item snapshots are never rewritten. No fictitious payout, cash transaction, bank transaction or financial income is posted for an adjustment.

Example: earned/payable 3,920 GEL, USD payment equivalent 3,900 GEL, adjustment +20 GEL, remaining zero. An equivalent 3,950 GEL payment produces adjustment −30 GEL and no new 30 GEL future advance. Applied employee advances, existing rounding advances and external deductions remain part of the existing covered-salary calculation. The adjustment amount is reconciled again against saved payout values inside the transaction.

Historical **ნაშთის დახურვა** appears alongside the existing pay-remaining button, for Owners only. It shows salary, actual paid amount, exact remaining/adjustment and explicitly states that no additional cash/bank payment occurs. Reason, approval and (for >10 GEL) large-difference confirmation are required. It creates only the immutable closure record. There is no automatic historical cleanup.

The scope is confirmed Israeli **GEL allocation settlements** (`uses_allocations=true`), matching the existing pay-remaining workflow. Legacy pre-allocation USD carry snapshots do not prove a currently outstanding balance after later carry consumption; they are deliberately not rewritten or automatically waived. Any legacy USD reconciliation needs a separately reviewed, audited operation. Approved closures have no edit/delete/undo UI in this scope.

## Storage, reports, authorization and concurrency

One additive migration, `2026_12_14_120000_create_salary_rounding_closures.php`, creates `salary_rounding_closures`. It stores unique settlement ID, optional actual payout ID, original pre-operation outstanding GEL, signed adjustment, reason, approving user and timestamp. Foreign keys restrict deletion. Existing settlement/payout/carry rows are not backfilled or changed; rollback deliberately retains approval evidence. Production must apply this new additive migration before activating the code. It has run only in ephemeral tests and the owned disposable PostgreSQL preview schemas.

The unique settlement constraint prevents repeated adjustments. Both creation and historical closure require an active Owner on the server. Closing uses the established Israeli balance anchor → Doctor → settlement lock order. A payout/closure race therefore either records the additional actual payment or closes the balance, never both. New-payout approval is included in the existing request hash; exact retries return the original payout, and a changed confirmation with the same request key fails. Cash/posting/approval changes roll back together on failure.

`SalarySettlement::unpaidAllocations` excludes approved closures; `IsraeliSalaryPayoutService::remaining` returns zero for them. The salary history displays actual paid amount, signed adjustment, zero remaining and **სრულად დახურული**, with approval reason/actor/time. The existing payout-history reader exposes the adjustment separately on the latest payout and preserves original currency/paid values. Saved per-item receipt snapshots remain historical evidence rather than being rewritten as fictitious paid work. Cash/bank reports continue to read actual financial movements only. No new carry ledger or duplicate accounting mechanism is introduced.

## Verification

- Final isolated payroll/financial regression: **191 tests / 1,416 assertions passed**. Includes rounding approvals, all four requested historical amounts, selective therapy, allocations, orthopedic/manual salaries, Owner Split, compensation precision, advances, cash funding and withdrawals. The Pest debug runner reports a shell exit code of 1 even on success; its final structured result explicitly reports `passed`, with all 191 tests passing.
- Rendered JavaScript controls: Clinic and Israeli select-all/deselect-all checks passed.
- Native PostgreSQL: **6 checks / 2 independent-process concurrency pairs passed** (`close/close`, `pay/close`). Both workers start from a barrier; exactly one succeeds, remaining is zero, and only one closure or one additional actual payout is present. The real new migration, including unique/FK constraints, is applied to a fresh synthetic schema. Existing old table structures are generated from synthetic fixtures, so this is not a full production-schema migration rehearsal.
- Final evidence is ignored under the original checkout's `storage/framework/testing`: `rounding-release-final-tests.txt`, `rounding-release-pg.json` and `rounding-release-pg-log.txt`.
- Preview login and Doctor Compensation page return HTTP 200. Browser automation was attempted but the helper failed to start (`The system cannot find the path specified`); no screenshot/pixel-layout verification is claimed.

## Synthetic preview

The preview runs at `http://127.0.0.1:8894` and uses only a fresh schema in the owned disposable PostgreSQL database `renome_payment_concurrency` at port 55448. A fixed-host/database and exact `data_directory` guard runs before application access; the regular ERP database/port 5432 and its `.env` are never used. There are no clinical migrations in this worktree. Existing PostgreSQL-only financial locking is preserved; a file-backed SQLite preview is intentionally unsupported. The earlier rejected SQLite setup is not an active preview.

Current Owner entry:

`http://127.0.0.1:8894/__rounding-preview/2866dffd1a6a70b192756f091ac79eecc5f831809e818fa4`

Open the synthetic doctor **დემო დამრგვალება**. There is an existing 3,920 GEL salary with a 1,560 USD payout at 2.5 (3,900 GEL) and 20 GEL outstanding. Another 3,920 GEL visit remains available for a new selective payout. Choose the Israeli source, enter the desired USD amount/rate, then explicitly check closure, enter a reason, confirm the exact amount and confirm the large difference when required. Alternatively open salary history and use **ნაშთის დახურვა** on the existing 20 GEL balance. All data and money movements are synthetic.

The PHP preview helper is running on localhost (PID recorded during setup: 13056); the owned PostgreSQL cluster remains running for it. The preview script refuses to overwrite an existing setup. To restart the PHP helper, from this isolated worktree:

```powershell
php -d memory_limit=1G -S 127.0.0.1:8894 -t public scripts/salary-rounding-preview.php
```

For a new disposable preview, set `ROUNDING_PREVIEW_PG_DATA` to the resolved absolute owned cluster data-directory and run `php scripts/salary-rounding-preview.php setup` once. It creates a new schema and applies this worktree's migrations there only. Use the printed token URL. Do not run migrations from the original mixed development checkout. The local vendor/build junctions are read-only reuse of installed dependencies/assets, not release files.

## Changed files

- `app/Filament/Actions/DoctorSalaryAction.php`
- `app/Filament/Actions/SalaryAllocationFields.php`
- `app/Filament/Concerns/InteractsWithDoctorSalary.php`
- `app/Models/SalarySettlement.php`
- `app/Models/SalaryRoundingClosure.php` (new)
- `app/Services/DoctorSalaryHistory.php`
- `app/Services/IsraeliDoctorPayoutHistory.php`
- `app/Services/IsraeliSalaryPayoutService.php`
- `app/Services/SalaryRoundingClosureService.php` (new)
- `resources/views/filament/resources/doctors/israeli-payout-details.blade.php`
- `resources/views/filament/resources/doctors/salary-allocation-totals.blade.php`
- `resources/views/filament/resources/doctors/salary-payout-history.blade.php`
- `database/migrations/2026_12_14_120000_create_salary_rounding_closures.php` (new)
- `tests/Feature/IsraeliDoctorSalaryFinanceTest.php` (new requested difference label replaces old hidden-difference expectation)
- `tests/Feature/IsraeliRoundedSalaryPayoutTest.php`
- `tests/Support/salary-rounding-closure-postgres.php` (new)
- `tests/Support/SalaryRoundingPostgresScenarios.php` (new)
- `scripts/salary-rounding-preview.php` (new; synthetic development helper)
- `docs/owner-salary-rounding-closure.md` (new)

Local autoload/Pest harness helpers and generated databases/assets are not release files. The PostgreSQL test helper reuses the existing guarded environment and requires fresh output paths; it does not connect to production. Only the 19 files listed above belong to this release. No clinical code, migrations, navigation, catalogs or Assistant permissions are included.

## Historical balance compatibility

Synthetic regressions verify 20 GEL, 10 GEL, 1.15 GEL and 22.05 GEL without rewriting saved payouts, changing financial movements or creating carry. Every closure requires an active Owner, a reason and confirmation of the exact current amount. The additional large-difference confirmation is required for 20 and 22.05 GEL; it is not required for exactly 10 or 1.15 GEL. The threshold is strictly greater than 10 GEL.

Amount compatibility does not identify or approve production records. Each real balance must belong to a confirmed Israeli GEL allocation settlement, remain outstanding and have no prior closure. Legacy USD/non-allocation balances are outside this workflow. Nothing automatically closes historical balances.

## Production procedure (not executed)

Use a production checkout containing only the approved release, preserving generated storage/fonts changes. Verify the deployed base is `4ecec968b20338e0ec88da10f31f0b5775d15da6` and compare fetched `origin/main` against the exact release commit from the release report. Stop if either differs. Enter maintenance mode before changing code. Run the existing encrypted private backup workflow and verify successful database backup creation before continuing:

```sh
php artisan down
php artisan backup:run --only-db --isolated=1
php artisan backup:list
# Verify the new backup succeeded and is available in the configured private backup storage.
# Fast-forward only to the exact approved release commit after the revision checks.
git merge --ff-only "$RELEASE_SHA"
php artisan migrate --path=database/migrations/2026_12_14_120000_create_salary_rounding_closures.php --force
php artisan optimize:clear
php artisan view:cache
php artisan up
```

Set `RELEASE_SHA` to the full commit hash from the release report. Keep maintenance mode active if backup, migration or cache preparation fails. Reload long-running PHP/queue processes using the established production service procedure before reopening if required by that environment. No dependency or asset rebuild is introduced by this release. Do not run migrations from the mixed clinical development checkout.

The migration creates one empty table and its indexes/foreign keys. It has no backfill, data rewrite or automatic closure. Foreign-key creation can briefly lock referenced tables; schedule a maintenance window. The baseline must already have `salary_settlements`, `salary_payouts` and `users`. Production schema was not accessed by this release task.

## Rollback

The migration's `down()` deliberately preserves financial approval evidence. Do not use migration rollback to remove this table or delete closure records. Once even one closure has been approved, the prior application ignores that closure and can reopen its waived balance, risking a duplicate payout. In that case, suspend salary payouts and use a forward fix (or a separately verified compatibility release retaining closure guards), preserving all approval records and real movements.

If no closure has ever been recorded, a separately reviewed application-code revert can restore the prior release while retaining the additive table. Verify absence of closures read-only before choosing this route. Do not blindly restore a pre-release database backup over later legitimate financial transactions; disaster recovery requires transaction reconciliation. No rollback or deployment is performed as part of preparation/push.