# Clinical patient selector: local performance findings

Measured on 21 December 2026 using 5,000 synthetic patients only. No production connection, patient-data export, or production load test was used.

## Search flow and identified delay

The clinical form uses a Filament searchable Select. The installed `CanBeSearchable` default delays searches by 1,000 ms. After that delay the selector calls `callSchemaComponentMethod` → `getSearchResultsForJs` → the clinical search callback. Filament marks that endpoint renderless. The callback returns at most 30 ID/name/birth-date options, with no pagination count query, joins, eager loading, or per-result queries.

The real Livewire test search request made one patient query and zero laboratory queries. Typing a search does not update the selected patient ID or render the clinical workspace. Laboratory discovery runs when confirmed patient selection state renders the workspace. A selected doctor adds a filter; an empty doctor field permits all assigned doctors for the matching patient. Pending patient changes retain the existing patient until confirmation. No additional lab discovery call or state update was added to the search callback.

The installed select utility tracks `activeSearchId` and ignores superseded responses. This implementation remains in use; no custom result cache or stale-response handling was introduced.

The dominant **locally demonstrated** delay is the default debounce, not database execution or N+1 queries. The production incident's total latency has not been measured and may have additional causes.

## Changes

- Set a clinical-form-only debounce of 300 ms. A continuous typing burst with gaps below 300 ms still produces one search after the last keystroke. Pauses between 300 and 1,000 ms can now produce additional requests; no minimum-length restriction was introduced.
- Retain the existing Georgian/Latin names, partial names, phone, patient number, and personal-identifier matching. Add token-based `lab_display_name` alias matching locally to this selector, rather than changing other ERP patient searches.
- Preserve patient global scopes, restricted Israeli-only access, Owner visibility, birth-date labels, and the 30-result limit.
- No database migration or index changes.

## Comparable measurements

Same machine, synthetic 5,000-row fixture, seven callback samples per term (median), same framework and configuration. The PostgreSQL measurements replay the captured application SQL against the isolated local PostgreSQL 18 cluster, with seven EXPLAIN ANALYZE samples per term. SQLite callback/request measurements and PostgreSQL plan measurements are separate experiments.

| Measurement | Before | After |
|---|---:|---:|
| Search debounce | 1,000 ms | 300 ms |
| Partial-name callback median | 11.28 ms | 12.62 ms |
| Full-name callback median | 8.15 ms | 7.86 ms |
| Alias callback median | 5.75 ms, 0 results | 6.98 ms, 1 result |
| Livewire test request, partial name | 27.69 ms | 22.63 ms |
| Queries per callback / Livewire search request | 1 / 1 | 1 / 1 |
| Laboratory queries during search request | 0 | 0 |
| PostgreSQL partial-name execution median | 2.467 ms | 3.126 ms |
| PostgreSQL full-name execution median | 4.448 ms | 5.182 ms |
| PostgreSQL alias execution median | 2.247 ms | 2.944 ms |

The change removes 700 ms of intentional waiting. Debounce plus the measured test request is about 1,028 → 323 ms, **an estimate excluding real browser/network latency**, not an observed production end-to-end measurement. The alias predicate adds some SQL work; no database speedup is claimed.

## Plans, indexes, and deployment

All three local plans are `Limit → Seq Scan`. Existing migration-defined B-tree indexes on original first/last names and phone do not support the existing case-folded leading-wildcard substring predicates. The local fixture also has patient-number, personal-ID-hash, and patient-group indexes. Actual production index definitions/statistics were not queried. A trigram or expression index might help at much larger scale, but these bounded local execution times do not demonstrate a need, so none was proposed or applied.

Production-specific verification remains: actual index definitions and statistics, representative query plans/cardinality, browser/network timings, and request concurrency on the production dataset. That verification should use authorized read-only access, bounded EXPLAIN sampling, and aggregate timings/query counts without patient names, identifiers, or SQL bindings in logs.

The focused performance test stores only synthetic-fixture metrics and synthetic SQL under `storage/framework/testing`. `tests/Support/clinical-patient-search-plans.php` refuses connections outside its workspace-owned disposable cluster. The cluster was shut down after measurement. No production deployment is performed by this work.

## Patient-only discovery and Fill workflow

This supersedes the former doctor-required discovery behavior. Patient selection returns eligible open/completed work across dates and doctors, including established aliases and confirmed associations. Each row carries the original doctor's display name and a separate supported identity key (numeric Doctor ID or `employee:<id>`). Unmapped free-text names are never converted into guessed identities. Employee auto-selection requires the existing active/clinical-visible flags.

Fill populates an empty doctor field only. The browser batches the draft and auto-selection marker as deferred state updates, then sends one doctor-state request. The server resolves the work's actual assignment before preserving that draft. The follow-up render filters results by the newly selected doctor. Explicit doctor changes continue to clear stale links. Existing patient authorization, identity confirmation, remaining quantities, and duplicate validation remain in force.

Final bounded SQLite/Livewire workflow measurements (one synthetic patient and open job; separate from the 5,000-patient search experiment):

| Operation | Test request time | Total queries | Discovery queries |
|---|---:|---:|---:|
| Select patient with doctor empty | 60.27 ms | 14 | 1 |
| Type search while patient selected | 24.19 ms | 1 | 0 |
| Fill and automatically populate doctor | 63.07 ms | 17 | 1 |

Before this workflow change, patient-only discovery returned no work because of the doctor-required early return. That is a behavior baseline rather than a comparable timing measurement. A three-request update of draft/marker/doctor was also checked during development and made three discovery calls; the implemented single-request batch makes one. No cross-request discovery cache was introduced, so later requests recheck live authorization, assignments, and remaining quantities. Browser/network and production-cardinality verification remain necessary; the local numbers are not production latency claims.
