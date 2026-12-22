# Technician salary history warning cutoff

The missing Finance-link warning remains limited to confirmed fixed-salary payouts.
It is displayed only when `created_at` is at or after
`config('technician_salary.finance_warning_from')` and the Finance link is missing.
Missing creation timestamps are treated as historical. Salary month, settlement
date, and later edits do not determine eligibility.

The configured effective production warning cutoff for this release is
`2026-12-22T18:39:36+04:00` (Asia/Tbilisi), equivalent to
`2026-12-22T14:39:36Z` (UTC). This is an eligibility boundary, not a claim
that deployment has occurred.

The configuration default contains this exact instant. At deployment, ensure
`TECHNICIAN_SALARY_FINANCE_WARNING_FROM` is either unset (use the default) or
set to that same timestamp, then rebuild the normal Laravel configuration cache.
Verify the effective value with:

```sh
php artisan config:show technician_salary
```

If rollout requires a different activation boundary, agree and document the new
timestamp before deployment. Keep the chosen timestamp unchanged on subsequent
deployments; never use a moving date or calculate it from the current time.

This is a presentation-only cutoff. No financial records are generated, repaired,
or changed, and existing integrity checks and cancellation workflows remain active.
No migration or historical backfill is required.
