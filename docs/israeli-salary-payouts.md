# Israeli doctor salary allocations

The existing Israeli lab salary calculation still determines the GEL salary and snapshots the selected work. The payout form now records one or more allocations, each with cash source (Clinic/Israeli), currency, amount, and a USD rate when needed. GEL equivalent is rounded per row to two decimal places; USD is multiplied by the entered GEL-per-USD rate. The rate values the payment against the salary and never converts a cash balance.

Payments use compact Filament table rows with one live summary directly below the work selection. New rows default to USD / Israeli, load today's official rate through the existing `NbgExchangeRate` service, and fill the unpaid amount left after other rows. Payments are dated today, independently of the work period. Switching currency refills that row: GEL uses the remaining GEL amount; USD divides it by the row's rate. Editing amount/source/rate or adding other rows does not overwrite a custom amount or rate. If NBG is unavailable, the rate remains editable and a warning asks for manual entry.

Summary amounts use one font size. Remaining salary is neutral, an exact allocation is green, and excess input displays its positive value as orange Advance. Manual excess remains editable and visible; existing final-save validation still prevents recording more than the unpaid salary.

Each row's Fill remaining action replaces its amount with the salary less previous payouts and all other rows. It rounds to cents, reducing by one cent if nearest rounding would overpay. Thus 5,200 GEL at 2.61 fills 1,992.33 USD, equivalent to 5,199.98 GEL; an additional GEL row can cover the remaining 0.02. No exchange or cash-posting logic changes are involved.

`IsraeliSalaryPayoutService` fixes the salary and posts the first payout in one database transaction. Further payouts reference the same immutable salary settlement. Remaining salary is the fixed salary minus the sum of recorded payout equivalents; it stays in the Salaries overview even after all included lab work has been finalized. A new payout cannot exceed that remainder. The shared allocation fields show salary, total previously paid, allocated equivalent, and remaining amount.

`salary_payouts` stores each submission with a unique request key and normalized payload hash. `salary_payout_allocations` stores its source, original amount/currency, exchange rate, and GEL equivalent. Matching retries return the original payout; changed payloads with a reused key fail. Doctor/settlement and shared cash locks serialize competing salary requests. Insufficient source/currency funds or a closed Clinic cashier roll back the entire submission, including any earlier allocation in that request.

Clinic allocations use `FinanceManager` and its existing Cashier mirror. Israeli allocations use `PartnerFinanceTransaction` cash expenses. Each expense has a unique allocation reference. The old automatic Israeli salary cash posting is skipped for allocation settlements, so there is no second deduction. Current Cash reads these same existing ledgers. For 1,000 Israeli USD at 2.70 plus 2,500 Clinic GEL, salary paid is 5,200 GEL, Israeli USD decreases by 1,000, Clinic GEL decreases by 2,500, and Israeli GEL is unchanged.

Allocation history is expandable, with every payout's timestamp, original currency, cash source, USD rate, equivalent, total paid, and remaining salary. The salary history retains the included work details. Payouts and their cash entries cannot be edited/deleted independently. Existing pre-allocation salary history and carry records remain unchanged; the new flow tracks partial payments in GEL against their own salary snapshot.

The migration is additive and does not rewrite existing salaries or finance transactions. Foreign-key indexes support payout totals and eager-loaded allocation history. Clinic payroll and Israeli doctor calculation formulas are unchanged.

## Therapy visit selection — local refinement, December 11, 2026

The existing salary modal now supports individual visit selection for Clinic and Israeli visits. All eligible visits are initially checked. Each row and the table header use the same Filament checkbox component and compact table styling as orthopedic salary rows. The header supports select-all/deselect-all and partial selection. Unchecked visits remain visible for reselection; the salary preview, advance deduction and payable amount use only checked visits. Changing the source or date period refreshes selection to that period's eligible visits, following the existing laboratory selection behavior.

`DoctorCompensationCalculator`, `SalarySettlementService` and `IsraeliSalaryPayoutService` accept an optional visit-ID selection. `null` preserves existing callers' behavior; an empty array explicitly selects no visits. The shared calculator applies the visit filter before calculating percentages, item amounts, expenses and rounding. The settlement service checks integer/unique IDs against eligible unpaid visits for the doctor, source, period and cutoff while holding the existing doctor locks, locks included items, and recalculates before recording the same existing settlement snapshots and accounting entries. Unselected visits have no settlement items and remain available even when older than a selected visit. The existing earliest-unpaid period calculation already supports this.

Israeli request hashes include the normalized visit selection, so exact retries return the original payout while changing selected visits with the same key fails. Orthopedic-only submissions keep the existing null selection/hash and payout behavior. Existing salary advances, per-visit/fixed/percentage settings, currencies, exchange rates, cash/bank methods, allocation carry and Owner Split calculations remain authoritative. Clinic bank payouts retain the existing bank payroll workflow; selection does not introduce an immediate independent bank debit. No historical payout, salary percentage, laboratory source or technician salary is changed. No migration is needed for this refinement.

Verification used the unchanged guarded SQLite `:memory:` database safety rules. **185 relevant tests / 1,464 assertions passed**, covering compensation, precision, authorization, Israeli laboratory/manual salary allocations, clinic payroll/cash/selection, doctor advances and Owner Split. The final strengthened selection suite separately passed **7 tests / 69 assertions**, including individual selection, all/none, recalculation, selected-only and later payouts, advances, cash/bank routing, stale/duplicate/foreign-doctor/foreign-source/out-of-period IDs and changed-request rejection. The actual rendered Clinic and Israeli select-all/deselect-all expressions passed `node tests/Support/therapy-salary-selection.cjs`. Run the focused PHP suite first to generate its ignored rendered-control fixtures. All six changed PHP files passed syntax checks and `git diff --check` passed.

Evidence: ignored `therapy-selection-regressions.txt` and `therapy-selection-final-focused.txt` under `storage/framework/testing/clinical-history`. No new full-suite, native PostgreSQL concurrency or interactive browser visual verification is claimed. Existing locking and accounting mechanisms are reused; this refinement's automated accounting checks ran on SQLite. All prior Clinical Treatment History changes remain uncommitted and untouched. No production data, commit, push or deployment was used.

Changed files for this refinement:

- `app/Filament/Actions/DoctorSalaryAction.php`
- `app/Services/DoctorCompensationCalculator.php`
- `app/Services/SalarySettlementService.php`
- `app/Services/IsraeliSalaryPayoutService.php`
- `resources/views/filament/resources/doctors/salary-calculation-modal.blade.php`
- `resources/views/filament/resources/doctors/israeli-visit-salary-items.blade.php`
- `resources/views/filament/resources/doctors/visit-salary-checkbox.blade.php` (new)
- `resources/views/filament/resources/doctors/visit-salary-select-all.blade.php` (new)
- `tests/Feature/TherapySalarySelectionTest.php` (new)
- `tests/Feature/IsraeliDoctorSalaryFinanceTest.php` (retry now includes the explicitly selected visit IDs)
- `tests/Support/therapy-salary-selection.cjs` (new)
- `docs/israeli-salary-payouts.md`
