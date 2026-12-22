# Targeted fixes following the 79f1dec audit

Implemented the three previously confirmed issues without repeating the audit or changing cash closing/reconciliation.

## Therapy visit discovery

`ClinicalRecordForm` passes the selected canonical doctor identity into `ClinicalTherapySources::options()`. Discovery and `ClinicalRecordWriter` share the same exact legacy Doctor identity check. Namespaced Employee identities receive no legacy visits because the existing visit schema has no explicit Employee-to-Doctor mapping. Names and coincident numeric IDs are never used as a mapping.

Patient/doctor changes refresh the existing workspace and clear staged source links and source-backed drafts. The laboratory auto-doctor path preserves its laboratory draft. Independent saving validation, patient authorization, current-record exclusions, duplicate/date checks and inferred-classification confirmation remain in place for Clinic and Israeli patients.

## Cash search count

`HasFinanceOverview` counts a clone of the fully filtered cash row query before pagination. The existing cash pagination caption uses that count, including all-date historical search and zero results. Existing search-clear hooks reset pagination and restore the selected period. Financial summary queries, cash movement aggregates, balances, liquidity, accounting calculations and closing/correction services were not changed.

## Employee English names

`ClinicalExportNames` stores explicitly confirmed Employee names on the namespaced Employee identity instead of skipping it. `ClinicalHistoryReader` loads the English columns alongside the existing doctor-name fields so subsequent requests and sessions can resolve saved Employee names. Individual-record and full-history PDF controllers continue to use their existing authorization, fingerprint checks, confirmation and PDF templates.

Writes require explicit confirmation and an identity present in the authorized patient history. Georgian names and Latin-name fallback remain intact. Normal Doctor identities keep their existing English fields and behavior. A GET never overwrites confirmed names.

New migration: `2026_12_22_130000_add_english_names_to_employees.php`. It adds nullable `first_name_en` and `last_name_en` columns only; no historical backfill.

## Validation and release requirements

Focused synthetic regressions cover matching/different doctors, colliding Employee identities, forged item/visit submissions, corrections, dates, cancellation, duplicate exclusion, stale staged state, clinical confirmation, fresh-session Employee and Doctor PDF persistence, both patient groups, existing authorization, cash counts across pages, zero results, filter preservation, search clearing and unchanged financial values.

Result: **34 distinct focused regression cases passed**. PDF-path tests rendered actual PDFs. Only affected failed cases were rerun during implementation. No remaining implementation blockers were identified.

The completed automatic closing implementation, including `2026_12_22_120000_create_cashbox_closing_audits.php`, remains unchanged and disabled by default. Its 49 regression tests and four PostgreSQL concurrency scenarios were not repeated. No application or production database was accessed or migrated.

Preservation verification: all **30** explicitly retained cash-closing application, test, configuration, migration and documentation files have identical SHA-256 fingerprints before and after these changes.

For a future reviewed release, apply both additive migrations if they are pending, before publishing code that reads/writes the new schema. From that release's application directory:

```sh
php artisan migrate --path=database/migrations/2026_12_22_120000_create_cashbox_closing_audits.php --path=database/migrations/2026_12_22_130000_add_english_names_to_employees.php --force
```

Already-applied migrations are skipped. These three fixes require no new scheduler, queue worker, backfill or permission changes. Keep `CASHBOX_AUTOMATIC_CLOSING_ENABLED=false`; releasing these fixes does not authorize activation of automatic closing. The existing separate closing activation requirements still apply.

Production deployment has not been performed. See [combined release instructions](cash-clinical-release.md) for deployment, scheduler verification, activation and safe disable commands.
