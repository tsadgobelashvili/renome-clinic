# Final release: informational rounding and isolated review holds

The feature remains disabled by default. No migration is required.

Historical rounding classification is read-only. It requires complete confirmed
legacy evidence, no incremental allocations, unchanged current/historical receipt,
expense, work, quantity and rate inputs, and exactly reproduced historical base
distribution and independent half-up percentage rounding. The source header must
reconcile to its items; existing Owner Split validation independently verifies the
counterpart obligation and recipient accounting. Neither party may have new
payable compensation. Only the two resulting over-allocation review reasons can
be replaced with informational metadata. All other review reasons disqualify proof.
There is no GEL/tetri threshold and no list of exempt visit IDs.

Actual historical allocations remain the subtraction baseline. No payment,
balance, clawback, closure, write-off or accounting correction is created.
If a later receipt generates entitlement, it uses the actual recorded baseline;
the informational classification never adds the historical cent back.
Unproved cases remain blocked; a production scan may therefore retain holds.

Blocked and informational zero-payable rows are excluded from initial and reset
salary selections and select-all options. Their checkboxes are disabled while
their evidence remains visible. Explicitly submitting a blocked ID still fails
server validation. Default Clinic service finalization also quarantines blocked
visits before selecting its eligible sources. Batch payroll already uses its
filtered approved visit IDs. Israeli policies are unchanged.

Visits 635 and 34 retain the existing procedure_eligibility_changed protection;
no application code hardcodes their IDs. They cannot contaminate an unrelated
valid selection or default finalization for the same doctor.

Validation: three focused synthetic PostgreSQL scenarios passed, covering
unchanged historical allocations, a proven one-tetri difference per party,
subsequent receipt residuals, a genuine small expense correction that stays
blocked, excluded eligibility holds, initial defaults, explicit forged selections,
and both default and explicit valid salary finalization. Previous PostgreSQL
suites and unrelated audits were not repeated.

## Future production release and activation (not executed)

Deploy through the existing approved release process, retain all previous audit
and allocation migrations/data, and leave the flag false while verifying:

```bash
php artisan config:show clinic_compensation
php artisan clinic-compensation:inspect --visit=1111
php artisan clinic-compensation:inspect --visit=635
php artisan clinic-compensation:inspect --visit=34
php artisan clinic-compensation:inspect
```

The read-only output includes historical_rounding_information separately from
owner_review_reasons. Verify proof results, review quarantine, valid payout
selections and pending Owner obligations before explicit Owner approval to enable.

After production deployment and Owner approval only, from the application root:

```bash
python3 - <<'PY'
from pathlib import Path
p = Path(".env")
lines = [s for s in p.read_text().splitlines()
         if not s.startswith("CLINIC_INCREMENTAL_COMPENSATION=")]
p.write_text("\n".join(lines) + "\nCLINIC_INCREMENTAL_COMPENSATION=true\n")
PY
php artisan config:cache
php artisan queue:restart
php artisan config:show clinic_compensation
```

Reload other long-lived application servers through the normal release procedure
(Octane: `php artisan octane:reload`, if used). No scheduler changes are required.
Automatic cash closing configuration is untouched.

To deactivate, pause compensation finalizations, run the same Python snippet with
`false` instead of `true`, rebuild configuration and restart/reload workers.
Retain ledger-aware code and immutable financial/audit records. Do not roll back
the allocation or approval migrations.
