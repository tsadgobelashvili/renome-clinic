# Clinical treatment history — local implementation

This module documents completed treatment independently of financial visits, payments, payroll and laboratory production. No production deployment or historical conversion is included. The changes must be reviewed before committing or deploying.

## Simplified implant placement form - December 15, 2026

The shared implant editor now exposes only procedure date, editable positive-integer quantity, manufacturer/system, clinical notes and optional tooth selection. Diameter, length, additional sizes and per-tooth dimension controls were removed from both creation and correction. Other procedure fields and behavior were retained.

Tooth/jaw selection supplies an implant quantity default; manual overrides are retained when staging, displaying and saving a procedure. Quantity can also be entered without teeth. Clearing all positions retains the existing quantity. Both JavaScript and server validation reject nonpositive/fractional quantities, preserving the existing implant maximum of 100. Missing quantities in legacy API payloads with selected teeth still receive their previous count default.

Historical dimension fields remain in saved data and audit evidence. Correction form data now carries a record-scoped procedure reference so omitted historical dimension values can be retained server-side; historical overrides are not silently discarded when optional tooth positions change. Nonempty historical dimensions continue to render. Empty dimension overrides no longer produce placeholder diameter/length strings in shared details or either PDF language. No migration or database rewrite was needed.

Verification: **103 clinical/export/authorization tests / 603 assertions passed** (`implant-delivery.txt`), plus the independently rechecked implant subset (**7 tests / 31 assertions**, overlapping), existing and new workspace Node checks, PHP syntax and whitespace checks. Real synthetic localhost HTTP/Livewire checks passed for shared creation/correction/details, both patient groups, bilingual PDF flows, assets and Assistant denial (`implant-preview-http.txt`). The original localhost port 8891 listener remains running. Browser visual checks remain unavailable as previously recorded.

Changed in this refinement: `resources/views/filament/clinical/workspace.blade.php`, `workspace.js`, `app/Services/ClinicalRecordWriter.php`, `app/Services/ClinicalHistoryPresentation.php`, `tests/Feature/ClinicalTreatmentHistoryTest.php`, `tests/Support/clinical-workspace.cjs`, and this report. No other procedures, permissions, sidebar, financial source workflows or production configuration were changed. No merge, commit, push or deployment occurred.

## Patient profile and automatic therapy integration - December 15, 2026

The profile's standalone odontogram/tooth filtering was removed. Both patient groups now use the compact shared history table with patient-scoped date-descending records and right-aligned header actions. The existing Add action preselects and locks the profile patient, saves through the existing writer and immediately refreshes the table. Empty tables retain Add. The form odontogram, shared details modal, PDF buttons, Owner-only correction/audit actions, other profile tabs and sidebar remain unchanged.

Source formats inspected in the existing models/services: `visits` supplies authoritative patient, doctor, visit date/type, cancellation and clinical narrative fields; `visit_treatment_cases` supplies optional therapy catalog IDs/names, custom service descriptions, dedicated text FDI positions, clinical comments and quantity. Doctor specialties identify manual therapy items; catalog category `therapy` is authoritative for catalog items. Financial prices/currencies/payments are separate and are not used by the clinical projection. The existing schema also supports treatment-note-only therapy visits with no service items; these now project through their original visit ID.

`ClinicalTherapyProjection` is read-only and shared by lists, details and source suggestions. Dedicated FDI lists support comma/space/semicolon/pipe/slash separators and JSON arrays. Clinical descriptions support whole FDI lists, explicitly labeled teeth/FDI clauses, and recognized procedure names followed by a number list. Prices, quantities, dates and visit references are never scanned as arbitrary tooth tokens. Ambiguous unlabeled numeric prose is intentionally left without extracted positions for Owner review. Explicit source procedure names are retained; endodontic/root-canal, restoration and filling terminology is recognized. Numeric-only therapy sources default to **ენდოდონტია / Endodontic treatment**, marked as inferred. Owner review uses the existing correction form and requires an explicit clinical confirmation checkbox for inferred source classifications. Confirmed default endodontic labels remain bilingual; choosing another procedure intentionally corrects the classification.

History reads do not create imported copies. Automatic performed therapy entries share the existing union reader with manual clinical records for both entry points. Future/cancelled/non-treatment sources are excluded. An Owner correction creates a linked, independently audited clinical record through the existing writer; the original automatic items are then suppressed by their exact source references. Source-item uniqueness, patient/source locks and original date/doctor/patient validation prevent duplicate or cross-patient links. Narrative-only sources are similarly reconciled by their JSON visit reference under a visit lock. No new tables or migrations were needed. Manual records with no explicit source reference remain independent: identical dates/teeth are not proof of identical treatment and are not heuristically merged.

Confirmed corrections preserve a clinical-only original source snapshot in immutable audit history. Subsequent source name/comment/positions/quantity/identity/date changes, cancellation, deletion or replacement are marked for review; saved clinical evidence is retained. Unreviewed inferred or changed-source procedures cannot enter either record-specific or full-history medical PDF exports. The existing editable English translation workflow, fonts and PDF design are reused; no external AI service was introduced. Removing an obsolete source reference through an Owner correction is explicit and audited. Original visit, laboratory, payment, bank/cash, doctor/technician salary and payroll records are not saved by clinical correction.

Verification: the broad selection passed **139 tests / 1,046 assertions** (`therapy-verified.txt`), covering clinical/patient/export/authorization plus Israeli salary finance and therapy salary regressions. After the final source/context guards, **6 focused integration cases / 76 assertions** passed, including both groups, empty state, locked patient, immediate refresh, safe extraction, narrative-only visits, inferred export blocking, Owner confirmation, source changes/deletion and unchanged nonempty financial sources. These runs overlap. Existing Node workspace checks, changed PHP syntax checks and whitespace checks passed. The synthetic localhost HTTP/Livewire checks also passed for creation/correction, shared row details, assets, patient groups, both PDF flows and Assistant denial. Confirmed therapy PDFs were rendered locally and visually inspected in both languages.

Two new zero-price synthetic therapy examples were added idempotently to the guarded preview, without resetting or editing previous records: `/patients/8?relation=3` (Clinic) and `/patients/9?relation=3` (Israeli), each with numeric-only teeth and explicit restoration examples. Both profile tabs and the main history returned HTTP 200. Port 8891 remains running. Owner login: <local-preview-login-omitted>.

Remaining verification limits: the browser host remains unavailable, so actual browser layout/console verification is pending; HTTP/Livewire tests do not replace it. No new native PostgreSQL concurrency or full-repository suite pass is claimed. Ambiguous text and visits lacking identifiable performed clinical content require Owner review rather than invented procedure evidence.

Changed files in this refinement:

- `app/Filament/Resources/Patients/RelationManagers/ClinicalHistoryRelationManager.php`
- `app/Filament/Support/ClinicalHistoryTable.php`
- `app/Filament/Support/InteractsWithClinicalPatientContext.php`
- `app/Services/ClinicalTherapyProjection.php` (new)
- `app/Services/ClinicalTherapySources.php`
- `app/Services/ClinicalHistoryReader.php`
- `app/Services/ClinicalRecordWriter.php`
- `app/Services/ClinicalHistoryPresentation.php`
- `app/Services/ClinicalHistoryExportService.php`
- `app/Services/ClinicalRecordExport.php`
- `app/Support/ClinicalToothNumbers.php`
- `lang/ka/clinical.php`, `lang/en/clinical.php`
- `resources/views/filament/clinical/workspace.blade.php`, `workspace.js`, `details.blade.php`, `summary.blade.php`
- `resources/views/filament/clinical/patient-history-header.blade.php` (new, scoped alignment style only)
- `scripts/clinical-preview.php`
- `tests/Feature/ClinicalTreatmentHistoryTest.php`
- `tests/Feature/ClinicalTherapyIntegrationTest.php` (new)
- `docs/clinical-treatment-history.md`

All existing uncommitted work remains in place. No merge, pull, rebase, commit, push, deployment or application database reset was performed.

## Patient management preview diagnosis - December 15, 2026

The reported table-only patient view was reproduced with the synthetic Assistant login. `PatientsTable::configure()` intentionally selects the restricted clinical patient table for that role; it has no patient creation, debt or management actions. The original active Owner/Administrator operational permissions remain intact. No Owner authorization regression was found. Browser-session identity was not inspected; the live HTTP role comparison establishes the distinction without claiming which account an unavailable browser was using.

Authenticated Owner requests to both lists and their create, edit and profile routes returned HTTP 200. The rendered Owner patient list contains the original Create link and debt action; its profile contains Edit, and the Israeli list contains Create. The Assistant comparison lacks those controls and continues to be denied clinical-module access. No ERP layout, policy, patient resource, clinical feature restriction or sidebar hover code was changed for this investigation.

The preview script now prints the Owner review link first and explicitly labels the Assistant link as a restricted permission test. Use the existing Owner login URL to switch the reviewing browser session: <local-preview-login-omitted>. Opening an Owner link in an HTTP test does not change a separate browser's cookie/session.

Live role comparison evidence is in ignored `patient-role-http.json`. Final verification passed **9 tests / 80 assertions** (`patient-management-final.txt`), covering actual Owner creation/editing and profile access for both groups, the original management actions, restricted Assistant controls/routes and clinical Owner-only isolation. Israeli fixtures respect the existing Latin-name capitalization and distinct payment interface. The existing synthetic database was not reset and the original listener remains on `127.0.0.1:8891`. No merge, commit, push or deployment occurred.

## Record-specific bilingual PDF buttons - December 14, 2026

The existing shared details modal now includes compact `PDF — ქართული` and `PDF — English` footer links on the left, with Close on the right. Both the main page and Clinic/Israeli patient tabs use the same action definition and export routes. The modal's existing entry key and patient define the export scope: exactly the currently displayed dated clinical entry, never another record or the patient's complete history. Existing full-history PDF options remain unchanged.

The record export reuses the existing presentation whitelist, DomPDF renderer, A4 design, fonts and private/no-store download headers. Georgian uses original saved values. English uses predefined translations for procedures, jaws/sides, headings and known materials. Teeth, quantities, numeric dimensions and dates are unchanged. Manufacturer/product names are preserved. No financial fields or correction audits enter the document.

Inspection found no configured clinical AI translation integration. English therefore opens a local manual translation preview: original Georgian free text is shown alongside required editable English fields; stored patient Latin and doctor English names are prefilled only when both name parts exist. Otherwise manual Latin spelling is required. Clinical/procedure/laboratory notes, recommendations, free descriptions/locations/sizes, unknown material text and unknown catalog procedure labels containing Georgian require manual translation. An unchecked accuracy/name-confirmation checkbox is mandatory on every English submission, including records with no free text. A source fingerprint prevents exporting a stale preview after the underlying record or identity data changes. Neither translations nor manually confirmed names overwrite saved clinical/patient/doctor data.

Future integration options are a locally hosted translation service/model, or an explicitly approved external translation API. Either requires a separate implementation and clinical review workflow; external transmission additionally requires explicit approval specifying the patient data and destination. No service was connected and no patient data was sent externally.

Verification: **97 relevant tests / 584 assertions passed** (`pdf-delivery.txt`). New coverage checks both modal sources/patient groups, record scope, structured terminology, preserved Georgian originals, required translations/names/confirmation, stale previews, PDFs and Owner/patient authorization. Real synthetic localhost HTTP/Livewire checks passed for the new Georgian download and English GET-preview/confirmed-POST PDF flow (`pdf-preview-http.txt`), plus existing creation/correction, profiles, assets and role isolation. New one-page Georgian/English fixture PDFs were rendered and visually inspected for layout, glyphs, translated text, clinical values and signature/footer placement. Changed PHP syntax checks and `git diff --check` passed. Browser visual measurement of modal footer alignment and browser console inspection remain unavailable as previously recorded; no browser verification is claimed.

The original local listener remains on port 8891. No migration, merge, commit, push or deployment was performed.

## Row details and patient profile permissions - December 14, 2026

The redundant visible Details action now uses an empty trigger view while remaining registered as the table's `viewClinical` row action. Its existing shared details modal is unchanged. Both the main page and patient profile use `ClinicalHistoryTable` and `filament.clinical.details`. Patient tooth filtering controls the list; opening a row shows the same complete date-group details as the main page.

Saved-record corrections and correction history are now permanently active-Owner-only at the policy and UI levels, independently of the temporary module-wide Owner gate. This supersedes earlier future-Assistant own-record editing permissions. Assistant creation/read permissions remain otherwise intact behind the temporary gate; saved records and audit entries were not rewritten.

The existing patient `მკურნალობის ისტორია` relation tab was retained and verified for Clinic and Israeli groups. It queries the same patient-scoped records without copies or synchronization. Global saves appear in this query; profile corrections update the same records shown globally. The existing bilingual PDF options remain in the patient tab. Partner profile routes continue to use the canonical patient profile.

Real localhost HTTP/Livewire smoke checks verified the registered row-details modal, record creation and correction, both patient groups, both PDF downloads, assets and Assistant denial. Browser visual/console access remains unavailable as previously documented.

Final verification: **92 clinical/export/isolation tests / 530 assertions passed** (`profile-final.txt`), including shared patient/global modal output, update reflection and cross-patient denial for both groups. Clinical Node workflow checks, changed PHP syntax checks and `git diff --check` passed. Owner preview and both synthetic patient clinical tabs returned HTTP 200; the original port 8891 listener remains running. No migration, integration, commit, push or deployment was performed.

## Main header simplification - December 14, 2026

The standalone laboratory association correction and audit header actions were inspected and removed. The global page now shows only Add; the existing patient export action is unchanged. No replacement buttons or sections were added.

Clinical link quantities, material, replacement and removal remain in the existing record correction/prosthetic editor. Saving removal of the final clinical link to a job releases its active clinical-patient association inside the same transaction and source-job locks. Remaining links in either fixation stage prevent release. The original association audit is retained, a release event is appended, and linking to a different patient still requires explicit identity/fixation confirmation. Laboratory source data is never saved by this flow.

The existing record correction history now also includes laboratory association events for its current and historically linked jobs, resolved from immutable record snapshots. Removed/replaced links retain their audit visibility. Authorization remains enforced by the existing Owner-only gate and record audit policy. The internal reassignment service and all historical audit rows remain available; its standalone UI is gone.

The existing localhost preview was refreshed through an authenticated HTTP request: Add was present and both removed actions were absent. The original localhost listener was retained. Browser visual/console access remains unavailable as recorded below.

Verification: **90 clinical/export/isolation tests / 484 assertions passed** (`header-final.txt`), including link release through the existing record action, retained association audit evidence in the existing audit modal, fresh confirmation before relinking, Owner-only access and financial/source isolation. Workspace Node checks, changed PHP syntax checks and `git diff --check` passed. No migrations or preview data changes were needed for this header refinement.

## Local review resumed - December 14, 2026

The existing uncommitted implementation and preview database were inspected and retained. HEAD remains `6cc8704`. Existing payroll and other working-tree changes were left in place without integration or modification. No merge, pull, rebase, commit, push, deployment, production access, database reset or application-database migration was performed.

The current runtime restriction is **active Owner only**, including navigation, record reads/writes, options, patient tabs, PDF routes and stale Livewire actions. This supersedes historical Assistant preview instructions below. The underlying Assistant role, patient access and future clinical policy remain intact and are tested separately without weakening the runtime gate.

Fixed during this review:

- Saving a correction to today's record could fail if its date was left untouched. Filament serializes an edit date with the current time, while the clinical field previously compared it with midnight. The clinical date limit now covers the whole current day; the writer still rejects future treatment dates.
- A direction filter on a multi-date record matched procedures from other dates. It now matches the actual procedure date, including the legacy parent-date fallback. Combined patient tooth/direction filters also match the same procedure. Tooth-filtered summaries exclude unrelated procedure rows.
- Laboratory alias/material searches incorrectly compared arbitrary text with an integer job ID, which is invalid on PostgreSQL. Only bounded numeric job numbers enter the ID predicate; alternative patient/material searches and `#number` lookup remain supported.
- The laboratory suggestions table now labels the source date as **Case date**, using the existing Georgian/English translation, instead of implying it is a treatment date.
- Preview upgrade seeding still impersonated Assistant after the Owner-only restriction. Synthetic seeding now uses Owner, and the preserved Assistant test login lands on its accessible patient list.
- Functional clinical/export test fixtures were updated to use Owner. Separate tests retain the underlying Assistant policy checks and verify current access denial, inactive Owner denial and revocation of an already-mounted editor.

Verification covers navigation and both patient groups; creation and audited correction; initial patient selection before/after procedures and confirmed patient changes; mixed directions and repeated tooth positions; surgical, therapeutic and prosthetic procedures; editable individual dates; optional/per-tooth implant dimensions; graft selection; completed doctor-filtered jobs, alternative patient-name search, editable prefill, explicit confirmation, partial quantities and duplicate/capacity checks; Georgian/English PDFs; and financial isolation.

Evidence from this review:

- The broader relevant regression selection passed **166 tests / 1,408 assertions** (`resume-delivery.txt`). After the final tooth-filter correction, the complete clinical/export/isolation subset passed **89 tests / 474 assertions** (`resume-module-final.txt`). These runs overlap and must not be added together.
- The clinical Node workspace checks passed, including the actual Blade-rendered Alpine expression, mixed directions, independent teeth, dimensions, partial lab quantities, patient context/draft preservation and procedure dates.
- `tests/Support/clinical-preview-http.cjs` passed against the real synthetic preview: Owner login, all **12** CSS/JavaScript assets (including Livewire), Livewire record creation with procedures entered before the patient, alternative-name laboratory discovery, correction without changing the date, clinic/partner profiles, both private PDF downloads, and Assistant clinical/export denial (`resume-http.txt`). This is HTTP protocol verification, not browser interaction or console verification.
- All **84** existing uncommitted PHP files passed syntax checks; the final changed clinical PHP files were checked again. JavaScript syntax and `git diff --check` passed.
- Both regenerated seven-page synthetic PDF fixtures were rendered with the existing Windows PDF renderer and all **14 pages** visually inspected: Georgian/Latin glyphs, structured English labels, headers, quantities, implant details, numbering and signature space were legible with no clipping observed.
- All **17** preview financial/source table hashes, including patient data, laboratory cases/jobs, payments, bank/finance transactions, salary settlements and payroll entries, were identical before and after preview upgrade and synthetic clinical creation/correction. The in-memory regression suite also verifies existing nonempty financial sources remain unchanged.
- One separate legacy `PatientProfileUiTest` still expects a single patient-name occurrence and an older component order. The name assertion fails identically with the saved HEAD classes (`resume-profile-baseline.txt`); the profile layout and its test were not changed in this review. No full-suite pass is claimed.
- Browser inventory/recovery returned **The browser access host is unavailable** and **Computer Use helper already has an active request**. The Owner explicitly chose to continue and report this limitation. Actual browser interactions, responsive layout measurements and browser console checks remain pending. No new native PostgreSQL/concurrency run is claimed.

The existing clinical migrations were already present in the isolated preview. The guarded `upgrade` command completed without resetting data; no new migration was introduced. An extra preview process started during discovery was stopped after elevated inspection identified the original listener. The original guarded PHP preview remains listening only on `127.0.0.1:8891` (HTTP 200 verified at handoff).

Preview: <http://127.0.0.1:8891/clinical-history>. Owner test login (no password entry required): <local-preview-login-omitted>.

Existing synthetic review examples remain available: patient `/patients/3?relation=3` has an unused 28-unit completed job; `/patients/4?relation=3` shows 26 of 28 units fixed; `/patients/5?relation=3` demonstrates individual dates and an alternative laboratory identity. Select the existing demo doctor and Prosthetics for laboratory suggestions. Original laboratory quantities and identities were preserved.

Files changed in this resumed review only:

- `app/Filament/Support/ClinicalRecordForm.php`
- `app/Filament/Support/ClinicalHistoryTable.php`
- `app/Services/ClinicalHistoryReader.php`
- `app/Services/ClinicalLaboratory.php`
- `resources/views/filament/clinical/workspace.blade.php`
- `scripts/clinical-preview.php`
- `tests/Feature/ClinicalTreatmentHistoryTest.php`
- `tests/Feature/ClinicalHistoryExportTest.php`
- `tests/Feature/ClinicalIsolationTest.php`
- `tests/Support/clinical-preview-http.cjs`
- `docs/clinical-treatment-history.md`

Additional synthetic logs, database backup, comparison hashes, rendered PDFs/images and diagnostic helpers are in ignored local testing/output directories. Work stops here for Owner visual feedback; all implementation changes remain uncommitted.

## Individual dates and doctor-based laboratory discovery — December 11, 2026

This section supersedes earlier date and patient-only laboratory discovery behavior. Previous local work is preserved.

Each procedure now stores a validated `treatment_date` in its existing clinical JSON details. New procedures default to the currently selected main date in the application's timezone; explicitly edited and previously staged dates are retained. Legacy rows without a date fall back to the parent record date without rewriting history. No laboratory or creation timestamp is used as treatment evidence. The editor, five-column details view, global/patient timeline and bilingual PDF show individual dates. The unified reader groups a clinical record by actual procedure date; chronological sorting and date-range export operate on those groups. Therapy reconciliation compares the linked source visit date with the procedure date. Timeline summaries use eager-loaded procedure data for each actual date instead of repeating the entire record's procedures.

Implant details are compact (`Straumann · 4 × 10 მმ`), preserve available dimensions and retain per-tooth overrides. Normal clinical views and PDFs continue to omit alternative source identities, laboratory identifiers/production quantities, account identities and audit data.

Authoritative laboratory relationships were inspected: `LabCase.doctor_id` and `assistant_employee_id` are distinct, mutually exclusive assignments; external sources retain `external_patient_name` and `external_doctor_name`. Automatic discovery uses the selected doctor's actual `doctor_id`, not a guessed employee/doctor ID equivalence. Completed jobs for the directly selected patient appear first, then that doctor's other eligible jobs, newest case date/work first. The safe projection returns patient display name, material, case date and quantities only. There is no authoritative source jaw/tooth field, so these remain empty/editable. The displayed laboratory date is the case date, not a claimed completion or treatment date.

The compact inline **ლაბორატორიაში მოძებნა** toggle enables manual search beyond the selected doctor, including doctor/assigned-person names, source patient names, job number, translated materials and date bounds. Automatic and manual results have ten-row server pagination. Search/date/doctor changes reset pagination. Selecting a doctor refreshes automatic suggestions without deleting staged manual procedures. Existing valid saved associations do not depend on the currently selected doctor's assignment. Browsing without a clinical patient is allowed; prefill/association requires a patient.

Clicking prefill on another source identity shows the clinical patient, laboratory patient, material and quantity and asks for explicit Georgian confirmation. It only prepares the draft. The separate clinical identity association is persisted during the explicit record save, inside the same transaction as fixation validation. A unique source-job constraint and stable source-job locks serialize competing patients/quantities. Existing saved links are also checked, including legacy links without an association row. Unconfirmed mismatches, conflicting associations, duplicate source/stage links and over-allocation are rejected. Later partial fixation reuses the confirmed association; original laboratory patient, doctor, material and quantities remain untouched.

The additive migration `2026_12_11_180000_add_clinical_lab_associations.php` creates `clinical_lab_associations` (unique source job, clinical patient, confirming user/time) and `clinical_lab_association_audits` (append-only confirmation/correction history). Its rollback deliberately retains clinical evidence. It has been applied only to guarded SQLite tests and the isolated synthetic preview. No date-column migration/backfill is needed because clinical details are already structured JSON. No application/production database migration was performed.

Owner-only actions expose association audits and a correction form with a required reason. Server authorization is independent of action visibility. A correction cannot contradict existing clinical fixation: first correct/remove the old source link through the existing audited record editor, then reassign the association with a reason. The old association remains in immutable audit history. Assistants cannot reassign a source already associated with another patient. Normal laboratory editing access and Administrator permissions are unchanged.

Verification: **93 clinical/export/authorization tests / 807 assertions passed**, plus **20 existing patient export/profile regressions / 250 assertions passed**. After the final PDF table layout adjustment, **11 export tests / 60 assertions passed** again. Node checks cover existing workspace behavior plus current-date defaults, explicit dates, edited dates and main-date changes. All 71 uncommitted PHP files passed syntax checks. Evidence is in ignored `dates-lab-delivery.txt`, `dates-existing-exports.txt` and `dates-pdf-final.txt`. No new full-suite or native PostgreSQL/concurrency run is claimed; PostgreSQL-specific results below are historical. Locking/constraints are implemented but concurrent native PostgreSQL verification remains a limitation of this refinement.

The isolated preview keeps the same Assistant/Owner links and credentials. Patient #5 (`http://127.0.0.1:8891/patients/5?relation=3`) demonstrates two different procedure dates and 26 units fixed from a 28-unit job registered to **Demo Alternative Laboratory Name**, with two remaining. Another unused 28-unit job under that alias allows a fresh confirmation/prefill demonstration. Select the existing first demo doctor, then Prosthetics to discover it. Source names are synthetic only. Assistant/Owner login, patient #5 and its Georgian/English PDF routes returned HTTP 200. Existing preview data was not reset. The regenerated synthetic PDF fixtures render seven pages in each language with the new date column; Georgian text, dates, compact implant dimensions and actual 26-unit quantities were inspected. No new browser modal screenshots were obtained; the browser connection limitation from the prior refinement remains.

Changed in this refinement: clinical form/workspace/details/timeline/PDF views, patient-context trait, reader/presenter/writer, history entry model, laboratory discovery and association service, association migration/audit view, table Owner actions, translations, preview helper, clinical/Node tests and this document. No financial, payroll or source laboratory records were changed. Changes remain local and uncommitted; no commit, push or deployment was performed.

## Simplified details, patient selection and bilingual PDF — December 11, 2026

This newest section supersedes the earlier details-view and patient-change behavior in the implementation log below. All preceding uncommitted work is retained.

The normal details modal now shows patient, treating doctor and treatment date followed by four columns: procedure, teeth/location, actual quantity and clinical material/details. Notes and recommendations appear only when populated. Direction, laboratory identifiers and original source quantities, internal identifiers, account metadata, timestamps and audits are absent. A shared clinical presentation whitelist supplies this view and the PDF. No source relationship or audit data was deleted. A separate Owner-only audit action enforces its policy on the server; Administrator permissions were not expanded. The Close button retains its content width.

Initial patient selection preserves staged manual procedures and an unfinished manual draft. Changing an already selected patient restores the original selection while requesting explicit confirmation. Confirmation removes patient-specific laboratory and performed-visit links/drafts, preserves independent manual rows/drafts, and refreshes the new patient's laboratory projection. Stable client-only row keys preserve an edited manual row when earlier linked rows are removed. Cancellation preserves the original patient and draft state. Fixed patient profiles and persisted records cannot be reassigned. Source authorization and capacity validation remain server-side. Saving with a pending patient change is blocked until it is confirmed or cancelled.

Patient, doctor, date and procedures have explicit Georgian required messages. Field messages are not repeated in the workspace error summary; other server validation remains visible. Preparing procedures does not trigger complete-record validation.

The patient tab has **ისტორიის ექსპორტი**, available to authorized active Owner and Assistant users for both patient groups. Default options are Georgian and complete history; English and an inclusive date range are also supported. An authenticated, policy-checked download route returns a private, no-store PDF response without writing patient PDFs into public storage. It reuses the existing DomPDF dependency, Renome logo and configurable Unicode font conventions. Existing general PDF/Word exports remain unchanged.

The A4 document uses the unified reader, preserves explicit therapy reconciliation/deduplication, orders visits oldest first and repeats visit/date/doctor and column headers across pages. Clinical notes remain attached to the visit; long details are split for pagination. The last page has a blank doctor signature line, and every page is numbered. The export contains actual clinical quantities (26 fixed units in the synthetic 28-unit source example) and excludes finance, payroll, source identifiers/quantities, technicians and audit/account metadata.

Structured procedure, material, jaw and location labels have real English translations. Stored patient Latin-name and doctor English-name fields are used when available; otherwise the original stored names are preserved. Manufacturer/product names are preserved. The existing treatment catalog has no English-name field, so only exact known labels are translated; unknown catalog/manual names and free-text notes remain original and are clearly labeled in English exports. No external translation service or invented name spelling is used. The existing model has no separate English clinical-notes field.

Unicode fonts must contain both Georgian and Latin glyphs. The service checks the existing `EXPORT_UNICODE_FONT_PATH`, `EXPORT_UNICODE_BOLD_FONT_PATH` and `EXPORT_UNICODE_FONT_FAMILY` conventions, then installed Segoe UI or Noto Sans Georgian font pairs. A deployment without either needs those existing font settings configured; no new package or schema migration is introduced in this refinement.

### Current synthetic review and verification

- The existing isolated preview was upgraded without resetting its SQLite database or demo logins. Assistant: `local-preview-login-omitted`; Owner: the same URL ending `/owner`. The two synthetic patient links in the earlier compact-review section remain valid. Their laboratory source quantities remain 28 and the saved clinical quantity remains 26. No existing application or production database was accessed.
- **150 relevant tests / 2,292 assertions passed** in guarded SQLite memory, including the clinical module, new bilingual export, existing general patient-history export, authorization, administrator access, patient profile and security regressions. The final pagination/footer adjustment was separately rechecked with **11 export tests / 60 assertions passing**. Evidence: ignored `bilingual-delivery-regressions.txt` and `bilingual-final-pdf-verified.txt` under `storage/framework/testing/clinical-history`.
- Node workflow checks passed, including initial patient assignment, unfinished draft preservation, confirmed-change cleanup with an edited manual row, existing mixed directions/teeth/editing and laboratory 28-to-26 behavior. The actual rendered Alpine/Livewire expression was checked.
- All **68** current uncommitted PHP files passed syntax checks and `git diff --check` passed. Assistant and Owner preview login and clinical PDF download each returned HTTP 200; downloads used `application/pdf` and private/no-store cache headers. No new full-suite or native PostgreSQL run is claimed for this refinement. The earlier baseline failures and native PostgreSQL results below are historical.
- Synthetic Georgian and English sample PDFs are in ignored `output/pdf/clinical-history-synthetic-ka.pdf` and `clinical-history-synthetic-en.pdf`. Both final files were rendered through Windows PDF APIs into seven pages each; all pages were visually reviewed, including Georgian glyphs, English structured labels, repeated headers, clinical quantities and the blank signature area. These samples contain only synthetic fixture data.
- A simplified-modal screenshot remains unavailable: browser inventory reports **The browser access host is unavailable**, and the native Chrome connection failed with **unknown or expired node_repl continuation**. HTTP/Livewire checks do not substitute for browser layout inspection. No browser automation bypass was introduced.

The latest refinement changes the clinical form/table, patient-context trait, reader/presentation/export services, validation helper, policies, route/controller, clinical views/translations, preview helper, tests, documentation and ignored PDF-output rule. The complete cumulative path manifest is at the end of this document. No financial records, salary rules, laboratory production or production configuration were changed. No commit, push or deployment was performed; HEAD remains `6cc8704`.

## Compact form and immediate laboratory suggestions — December 11, 2026

The create/edit form now uses intrinsic desktop header widths of approximately 340px patient / 260px doctor / 150px date, with smaller labels and input heights. Fixed patient profiles retain the disabled, preselected patient field. Modal heading/content/footer spacing, field gaps and buttons are reduced within a clinical-only scope. The existing anatomical SVG, adult orientation, keyboard focus and 32 independent click targets remain; the chart now caps at 900px wide and 180px high. Procedure fields use content-sized horizontal rows instead of equal full-width columns. The Add/Update action sits with its fields. Added procedures and selected lab links use compact tables. Small viewports wrap the metadata/fields and scroll only the tables/odontogram locally.

Selecting **ორთოპედია** immediately displays the selected patient's completed lab jobs, independently of procedure or tooth selection. Jobs are fetched through the existing safe clinical projection when patient context is rendered, so switching directions needs no extra network request. Suggestions include job ID, material, actual available jaw (currently absent), source quantity, remaining stage capacity and **შევსება**. PMMA defaults to temporary fixation; zirconia defaults to permanent. An explicitly selected fixation stage remains editable. Fully recorded jobs are disabled for that stage.

**შევსება** populates the draft and editable source-linked table row; it never confirms, adds or saves a clinical record. For a 28-unit job the assistant can change actual quantity to 26, edit material/jaw/notes/positions, explicitly confirm, add the procedure and then save. The staged row stores its actual quantities in independent links, without retaining contradictory duplicated parent quantities. Multiple jobs remain supported; adding the same job twice is prevented. Unknown source jaw/positions stay empty. Manual prosthetic documentation remains available.

Changing a patient before staging procedures refreshes the server projection, remounts the draft with the new context and clears stale draft state. Attempting to change a patient after staging procedures restores the original patient with a warning; the assistant must remove those staged rows first. The client additionally refuses jobs absent from its current patient projection, and existing server-side patient/quantity checks remain authoritative.

Read-only details now present a single patient/doctor/date metadata row and a five-column procedure table (direction, procedure, teeth/location, actual quantity, material/details). Multiple linked quantities are summed for the quantity column; a differing original source quantity remains visible beside that source. Implant overrides, notes, historical values and source links remain available. Record author and timestamps are small secondary metadata. Audit history remains collapsed. The footer action reads **დახურვა**.

No additional migration is needed for this refinement. No accounting, payroll, debt or laboratory source workflow was changed. Existing demo records and credentials were preserved.

### Synthetic 28-unit review

The guarded `scripts/clinical-preview.php upgrade` command now idempotently adds two examples:

| Patient | Lab job | Source quantity | Clinical fixed | Available for permanent fixation |
|---|---|---:|---:|---:|
| დემო — ცირკონი 28 (შესავსები) | #3 | 28 | 0 | 28 |
| დემო — ფიქსაცია 26/28 | #4 | 28 | 26 | 2 |

In the running local preview, first sign in with the Assistant demo link, then open:

- [Available 28-unit patient](http://127.0.0.1:8891/patients/demo-tsirkoni-28-shesavsebi-klinikuri-demo-3?relation=3): add a clinical record, select **ორთოპედია**, see job #3 immediately, click **შევსება**, change 28 to 26, explicitly confirm, add and save. This demonstration will consume 26 units only in this synthetic clinical history.
- [Saved 26-of-28 patient](http://127.0.0.1:8891/patients/demo-piksatsia-2628-klinikuri-demo-4?relation=3): open the saved record to inspect the compact details table. Start a new prosthetic record to see the remaining two units for job #4. The upper-jaw value on this saved example is explicitly synthetic clinical input, not inferred laboratory information.

These exact IDs are from this existing preview, not production identifiers or assumptions for a fresh setup. Both source jobs were read back at 28; only job #4 has 26 clinical units. Both patient pages and Assistant → Owner → Assistant switching returned HTTP 200. Existing preview login credentials were unchanged.

### Compact refinement verification

- **133 relevant tests / 2,181 assertions passed** using guarded SQLite memory, including **58 clinical tests**, authorization, administrator access, profile history and security hardening. New cases cover jobs available before selecting a procedure, patient refresh/staged-row protection, 28→26→2, compact details and Close label, audited editing, and PMMA temporary-stage capacity.
- Node workflow tests passed for immediate prefill, no auto-confirm/save, 28→26 staging, original 28 preservation, remaining two, temporary defaults, fully recorded jobs, stale patient rejection and existing mixed-direction/independent-tooth editing. The actual rendered Alpine/Livewire expression was also checked.
- All 58 uncommitted PHP files passed syntax checks; `git diff --check` passed. Evidence: ignored `compact-delivery-regressions.txt` under `storage/framework/testing/clinical-history`.
- Actual browser inspection/screenshots remain unavailable: the refreshed browser inventory again reported **The browser access host is unavailable**. Pixel dimensions and spacing above describe implemented CSS targets, not browser-measured geometry. A measured 30–40% height reduction is not claimed. Visual review at desktop/mobile widths remains necessary in the running preview. No new full-suite or PostgreSQL run is claimed for this UI-only refinement; previous baseline and native results below are historical.

Changed in this refinement: `ClinicalRecordForm`, `ClinicalHistoryTable`, `ClinicalHistoryReader`, `ClinicalLaboratory`, clinical workspace Blade/JS, odontogram, details view, Georgian labels, synthetic preview helper, clinical feature tests, Node workflow tests and this documentation. All changes remain local and uncommitted; no application/production database, commit, push or deployment was used.

## UI and workflow refinement — December 11, 2026

The existing uncommitted module was extended, not rebuilt. The add/edit form now uses a 7xl (approximately 1280px maximum) modal with a three-column patient/doctor/date header, compact direction segments, one anatomical adult-FDI SVG, conditional horizontal detail fields, a selectable lab table and an added-procedures table. The modal footer stays visible and actions align right. Smaller screens use two/one-column fields and local scrolling for the tooth chart and tables. Click-away/Escape closing is disabled; Cancel asks before discarding. A changed procedure draft must be added/updated in the table before the complete record can be saved.

Each procedure has its own direction and independent teeth; one record can contain surgery, therapy and orthopedics, including extraction and implantation at the same position. Switching the draft direction leaves the added rows intact. Added rows can be edited or removed before saving; editing restores structured values and independent lab links. Extraction and selected-position implantation quantities are calculated on the server. Positionless historical/exceptional implantation retains quantity-only entry. Common implant diameter/length apply to all positions, with optional per-position overrides. No REF, LOT, torque, healing abutments, photos or uploads were added.

The SVG has the requested adult orientation, distinct incisor/canine/premolar/molar silhouettes, direct click and Enter/Space selection, teal highlighting, visible focus, and upper/lower/both/clear controls. The patient tab uses the same SVG as a read-only history filter. Complete history retains general, jaw-level and quantity-only entries. The chart never represents current tooth status. Legacy deciduous positions remain valid in existing extraction records; the new interactive chart shows adult positions only.

Therapy documentation adds filling, root-canal treatment, restoration, cleaning, check and other procedures. It can reference the existing therapy catalog's clinical names without exposing prices. Explicit reconciliation links one clinical procedure to one performed `visit_treatment_cases` row for the same patient, doctor and date. A unique source relationship prevents double-linking. Only that linked item is omitted from the automatic visit projection; unlinked items in the same visit remain visible. Unlinking an audited correction restores the source item to the projection. Independent documentation remains separate even when date/doctor/teeth match. The user must choose the source explicitly; no fuzzy or silent matching occurs.

Inspected legacy visit teeth are text, e.g. `24, 25`, not a JSON array. Source prefill and tooth filtering parse explicit FDI tokens; they do not expand ranges or invent positions. Same-day performed visits are included using date comparisons even when the stored value contains a time.

Two further additive migrations extend the original five clinical tables:

- `2026_12_10_120000_add_clinical_procedure_directions.php` adds/indexes procedure direction, backfills it from the existing parent direction, and adds a nullable unique source-item foreign key. Existing clinical values and audit payloads are preserved. The parent direction remains a compatibility/summary field; new mixed records use `mixed`. Direction filters inspect procedure rows.
- `2026_12_11_120000_preserve_clinical_history_when_visit_item_removed.php` makes the optional financial source link `ON DELETE SET NULL`, preserving the existing financial editor's ability to replace source rows. Clinical documentation survives and the original source ID remains in its audit snapshots. Newly created replacement source IDs require explicit manual reconciliation; no identity is inferred.

Both migrations were applied only to guarded ephemeral test databases and the isolated synthetic preview. No existing application/production database was connected or migrated. To upgrade the already initialized synthetic preview without resetting data or changing logins:

```powershell
php -d memory_limit=1G scripts/clinical-preview.php upgrade
```

This idempotent preview-only command adds one synthetic mixed-direction example if missing. Review through the existing demo Assistant/Owner links or the existing local login. Current demo credentials were preserved. Start/restart the localhost server using the command below if needed.

Final refinement verification:

- **54 clinical tests / 238 assertions passed**, including mixed directions, same-tooth procedures, FDI validation, implant overrides, structured editing, exact source reconciliation, same-day therapy, lab confirmation/partial quantities, Livewire tooth filtering, draft protection, source replacement, audit preservation and financial neutrality.
- **128 relevant clinical/authorization/administrator/patient-profile regressions / 2,137 assertions passed**. The later source-replacement test and migration were additionally covered in the final 54-test run.
- **30 native PostgreSQL clinical checks passed**, including actual migrations, legacy-record preservation, JSON/text tooth filters, source reconciliation/replacement and two independent-session fixation lock/idempotency cases. Existing without-payment regressions also passed **159 checks / 18 scenarios / four concurrency pairs**. The owned disposable cluster was verified and stopped afterward.
- Node workflow tests passed for independent tooth selections, same-position procedures, direction changes, implant overrides, editing/removal, editable confirmed lab prefill and staged remaining capacity. The actual Blade-rendered Alpine/Livewire expression also parsed and bound the selected patient. Run `node tests/Support/clinical-workspace.cjs` after the clinical test run that exports the ignored rendered expression.
- All **58** new/modified PHP files passed syntax checks; `git diff --check` passed. Assistant and Owner auto-login returned HTTP 200 at `/clinical-history`, including switching Assistant → Owner → Assistant within one browser session. The preview router now clears the previous demo account session before switching, avoiding an authenticated-session password-hash mismatch redirect to login.

Evidence: ignored `refinement-delivery-clinical.txt`, `refinement-final-regressions.txt`, `postgres-clinical-refinement4.json`, `postgres-mode-refinement4.json` under `storage/framework/testing/clinical-history`. Earlier new failures were investigated and corrected; final relevant runs have none. The previously documented red full-suite baseline remains separate; a new full-suite pass is not claimed.

Browser visual inspection remains unresolved. The browser inventory reports `The browser access host is unavailable`; the native attempt expired with `unknown or expired node_repl continuation`. Actual 1440px/1920px layout inspection and screenshots were therefore not obtained. HTTP, rendered-binding and Livewire/Node checks do not replace visual review. No external image dependencies or browser automation bypass was introduced. Review Georgian alignment, modal scrolling and width in the running preview before approving the uncommitted changes.

## Local review

The isolated synthetic preview uses `storage/framework/testing/clinical-history/preview/clinical-preview.sqlite`. It does **not** load the application's `.env`, use its database, or reset an existing database.

```powershell
php -d memory_limit=1G scripts/clinical-preview.php setup
php -d memory_limit=1G -S 127.0.0.1:8891 -t public scripts/clinical-preview.php
```

Run setup only once. It refuses to overwrite an existing preview. Setup prints separate demo Assistant and Owner links; they are also derivable from the demo-only token in the ignored `preview/preview.json`. No account password is printed. The preview is bound to localhost, uses a separate session cookie and random session encryption key, and contains synthetic patients, doctors, completed lab jobs and clinical records only. The token login exists in the local router script, not in production application routes.

Open the Assistant link, then use **მკურნალობის ისტორია → + დამატება**. Review surgery and prosthetics, select a completed lab job, adjust its quantity and jaw, and explicitly confirm clinical fixation. Open either patient list and the patient profile's **მკურნალობის ისტორია** tab. The Owner link also exposes the clinical option lists. Switching demo links switches the account in that preview browser session.

To create a real individual local Assistant account after the module's local migration is approved, sign in as Owner, open **მომხმარებლები → დამატება**, choose **ასისტენტი**, enter a unique email, set a strong password privately, select Georgian and enable the account. No doctor assignment is required. Do not put passwords into shell commands, chat, logs, source files or seeders. The randomly generated demo account passwords are not intended for real use.

## Authorization

| Capability | Owner | Assistant | Administrator | Lab technician |
|---|---|---|---|---|
| Patient demographics and identifiers | Existing access | Read both groups | Existing access | Existing restrictions |
| Unified clinical history | Read all | Read all | Read all | Denied |
| New clinical records | Yes | Yes, any existing doctor | No | No |
| Correct clinical records | Any | Own only | No | No |
| Change patient after creation | No | No | No | No |
| Correct treating doctor | Audited | No after creation | No | No |
| Delete clinical records | No; use audited correction | No | No | No |
| Manage manufacturer/graft lists | Yes | No | No | No |
| Lab data inside clinical form | Safe completed-job projection | Same projection | Read linked clinical snapshots | Existing lab permissions |
| Financial, payroll, lab editing and user management | Existing permissions | Denied | Existing permissions | Existing permissions |

Assistant navigation contains the two patient lists, clinical history and normal account/profile controls. Financial patient summaries, payment/visit relations, exports, financial filters and actions are not included in Assistant schemas. Direct URLs, forged legacy relation components and treatment-plan Livewire methods are independently guarded. An Assistant's landing page is clinical history, not the financial Dashboard. Existing patient profile tabs retain their original order for existing users.

## Storage and relationships

The initial additive migration, `2026_12_09_120000_create_clinical_treatment_history.php`, creates:

- `clinical_records`: existing patient/doctor foreign keys, date, direction, notes, recommendations, creator/modifier, request identity, duplicate fingerprint, optimistic version and timestamps.
- `clinical_procedures`: multiple performed procedures and independent structured clinical details per record.
- `clinical_lab_links`: existing `lab_main_works` foreign key, fixation stage, actual clinical quantity and source/clinical snapshot.
- `clinical_record_audits`: immutable before/after snapshots with the actual modifying user and time.
- `clinical_options`: small Owner-managed manufacturer and bone-graft lists. There is no invented production catalog; setup adds demo values only to the synthetic preview.

Patient, doctor and lab foreign keys restrict source deletion. The optional therapy-item relationship permits source replacement as described above. Indexes support patient/date, global chronology, doctor, author and fixation lookups. Request keys and content fingerprints are unique. The clinical migrations' rollback deliberately retains documentation and audit evidence. It performs no historical rewrite and does not alter finance, payroll or laboratory schemas. **No migration has been run against the existing application database.**

`ClinicalRecordWriter` authorizes, validates and saves within one transaction. It locks the patient, current record and referenced lab jobs, validates all quantities, records server-controlled identities and increments the version. Stale edits and changed request replays are rejected. Exact duplicate records are rejected; deliberate distinct treatment should have distinct clinical details. Assistant edits cannot reassign the patient, creator or treating doctor. Original values remain in audits when procedure rows are replaced during a correction.

## Laboratory behavior and limits

The actual source is `LabMainWork`, attached to a `LabCase` whose status is `completed` and whose patient matches the clinical patient. Only job/case IDs, material, original quantity, case date and previously recorded fixation quantities are offered. Technician identities, payable quantities, rates, charges and financial data are not returned.

The inspected source has no jaw field and no dedicated completion timestamp. The UI states this explicitly, leaves jaw editable and labels the source date as **საქმის თარიღი**. It does not present `updated_at` as a completion date. Legacy cases without individual main-work rows may be documented manually.

Selecting a job prefills independent editable material, jaw and actual quantity fields. Every selected job requires explicit confirmation. Multiple jobs can be selected. The saved quantity can be less than the completed job quantity; remaining units can be recorded later. Temporary and permanent fixation have separate capacity totals, allowing the same construction to progress through both stages. Each stage cannot exceed the original job quantity across records; repeated source/stage links inside one record are rejected. Corrections exclude the record's old quantities when checking remaining capacity.

Lab completion does not generate a clinical record. No lab job, status, quantity, inventory entry, payment or compensation is saved by the clinical writer. The source relationship and independent snapshot are retained.

## Existing therapy

`ClinicalHistoryReader` unions new clinical documentation with eligible existing visit treatment, without copying visits into clinical tables. Therapy entries are read-only. They expose date, doctor, procedure names, teeth, quantities and clinical descriptions only; no treatment prices, receipts or balances are selected.

Existing visits have a treatment date and cancellation state but no separate performed/completed flag. The first implementation treats non-cancelled `treatment` visits dated today or earlier as performed. Future visits and consultation/diagnostic visits are excluded. Catalog items classified as `therapy` are included; manual items are included when the existing treating doctor has the `therapy` specialty. Ambiguous manual items without that classification are omitted rather than guessed. Treatment plans remain separate and are never read as performed treatment. Historical visit authorship is shown as unavailable because the visit model does not retain an author; it is not inferred from a payment actor.

## Verification

The repository's `Tests\DatabaseSafety` guard is preserved. Laravel database tests use only SQLite `:memory:`. Typical commands:

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='sqlite'
$env:DB_DATABASE=':memory:'
$env:DB_URL=''
$env:CACHE_STORE='array'
php -d memory_limit=1G vendor/pestphp/pest/bin/pest tests/Feature/ClinicalTreatmentHistoryTest.php
php -d memory_limit=2G vendor/pestphp/pest/bin/pest
```

Focused tests cover roles, direct URLs, forged Livewire relations, financial isolation, both patient groups, multiple procedures, optional implant dimensions, laboratory retrieval and editable prefill, explicit confirmation, partial/multiple-stage fixation, cross-patient/unfinished/duplicate rejection, unchanged lab sources, read-only therapy integration, record ownership, stale edits, duplicate submissions, audit snapshots, shared interfaces and byte-for-byte financial/lab row preservation. Existing patient, authorization and financial regressions are also run. Final counts and any baseline failures are reported with delivery.

`tests/Support/clinical-history-postgres.php` additionally exercises the actual new migration, the clinical/therapy union and independent PostgreSQL sessions competing for one job's remaining fixation quantity or replaying one confirmation. It reuses `IsraeliPaymentPostgresEnvironment.php`: the explicit disposable opt-in, loopback port 55448, database `renome_payment_concurrency`, test-only user and exact owned data-directory match are mandatory. It never boots Laravel or reads `.env`. Export a synthetic fixture by setting `VISIT_WITHOUT_PAYMENT_PG_FIXTURE` to a new ignored JSON path while running `VisitWithoutPaymentTest` in SQLite memory; then set `ISRAELI_PAYMENT_DISPOSABLE_PG=yes`, `ISRAELI_PAYMENT_PG_DATA_DIRECTORY`, that fixture path, and fresh `VISIT_WITHOUT_PAYMENT_PG_OUTPUT` / `CLINICAL_HISTORY_PG_OUTPUT` paths before running the native script. The runner strips the empty clinical fixture tables and applies the real clinical migration instead. Never point this harness at an application database.

Local verification: the final dedicated clinical suite passed **38 tests / 173 assertions**. The final combined clinical, authorization, administrator, patient-profile, navigation and HR role-separation run passed **141 tests / 2,265 assertions**. Native PostgreSQL passed **22 clinical checks**, including two independent-session lock/idempotency cases, plus 18 existing without-payment scenarios and four existing concurrency pairs (**159 checks**). All 51 new or modified PHP files passed syntax checks; `git diff --check` passed.

The earlier full-suite run completed **2,739 tests: 2,641 passed, 69 failures, 27 errors and 2 skipped**. It is not a green full-suite result. Three outdated role/navigation expectations were updated for the authorized Assistant role and clinical destinations; two profile regressions were corrected by appending the new tab after the existing tabs. Those cases pass in the final 141-test run. A targeted recheck reproduced 90 remaining failures/errors using both final code and the original HEAD versions of modified application classes loaded through an isolated class map. A separate hyphenated Finance test also reproduced its missing-method error with the HEAD classes. This is a targeted comparison, not a clean full-suite run on an untouched HEAD checkout. Examples include existing Finance/report contracts, missing payment request keys in old fixtures, bank classifications, payroll restrictions and legacy profile expectations. They remain outside this clinical implementation. No full-suite pass is claimed after the final corrections.

Ignored local evidence is under `storage/framework/testing/clinical-history`: `module-delivery.txt`, `final-regressions.txt`, `postgres-clinical-delivery.json`, `postgres-mode-delivery.json`, `full-suite.txt`, `full-failures-recheck.txt` and `baseline-all/results-fixed.txt` / `finance-all.txt`. These contain only synthetic test data. The synthetic preview returned HTTP 200, showed clinical history, and omitted the financial navigation link for the Assistant. Interactive visual inspection remains pending: the dedicated browser connection was unavailable, and automatic approval review rejected selecting the existing unrelated Chrome window. HTTP and Livewire checks do not replace that visual review.

No clinical code posts accounting entries, creates financial visits, changes patient group or debt, or invokes doctor/technician compensation. Existing financial workflows remain authoritative. Records have no deletion/cancellation UI in this first review; corrections are audited. Review workflow and presentation locally before authorizing a commit or deployment.

## Changed files

- `.gitignore`
- `app/Filament/Pages/ClinicalHistory.php`
- `app/Filament/Resources/ClinicalOptions/ClinicalOptionResource.php`
- `app/Filament/Resources/ClinicalOptions/Pages/ManageClinicalOptions.php`
- `app/Filament/Resources/PartnerPatients/Pages/ViewPartnerPatient.php`
- `app/Filament/Resources/PartnerPatients/RelationManagers/PartnerPaymentsRelationManager.php`
- `app/Filament/Resources/PartnerPatients/Schemas/PartnerPatientInfolist.php`
- `app/Filament/Resources/PartnerPatients/Tables/PartnerPatientsTable.php`
- `app/Filament/Resources/Patients/Pages/Concerns/InteractsWithPatientTreatmentPlanModal.php`
- `app/Filament/Resources/Patients/Pages/ListPatients.php`
- `app/Filament/Resources/Patients/Pages/ManagePatientTreatmentPlans.php`
- `app/Filament/Resources/Patients/Pages/ViewPatient.php`
- `app/Filament/Resources/Patients/PatientResource.php`
- `app/Filament/Resources/Patients/RelationManagers/ClinicalHistoryRelationManager.php`
- `app/Filament/Resources/Patients/RelationManagers/LabCasesRelationManager.php`
- `app/Filament/Resources/Patients/RelationManagers/PaymentsRelationManager.php`
- `app/Filament/Resources/Patients/RelationManagers/VisitsRelationManager.php`
- `app/Filament/Resources/Patients/Schemas/PatientInfolist.php`
- `app/Filament/Resources/Patients/Tables/PatientsTable.php`
- `app/Filament/Resources/Users/UserResource.php`
- `app/Filament/Support/ClinicalHistoryTable.php`
- `app/Filament/Support/ClinicalRecordForm.php`
- `app/Filament/Support/InteractsWithClinicalPatientContext.php`
- `app/Http/Controllers/ClinicalHistoryExportController.php`
- `app/Http/Responses/LoginResponse.php`
- `app/Models/ClinicalHistoryEntry.php`
- `app/Models/ClinicalLabLink.php`
- `app/Models/ClinicalOption.php`
- `app/Models/ClinicalProcedure.php`
- `app/Models/ClinicalRecord.php`
- `app/Models/ClinicalRecordAudit.php`
- `app/Models/Patient.php`
- `app/Models/User.php`
- `app/Policies/ClinicalOptionPolicy.php`
- `app/Policies/ClinicalRecordPolicy.php`
- `app/Policies/PatientPolicy.php`
- `app/Providers/Filament/AdminPanelProvider.php`
- `app/Services/ClinicalHistoryExportService.php`
- `app/Services/ClinicalHistoryPresentation.php`
- `app/Services/ClinicalHistoryReader.php`
- `app/Services/ClinicalLabAssociation.php`
- `app/Services/ClinicalLaboratory.php`
- `app/Services/ClinicalRecordWriter.php`
- `app/Services/ClinicalTherapySources.php`
- `app/Support/ClinicalCatalog.php`
- `app/Support/ClinicalToothNumbers.php`
- `app/Support/ClinicalValidation.php`
- `app/Support/PanelPageAccess.php`
- `database/migrations/2026_12_09_120000_create_clinical_treatment_history.php`
- `database/migrations/2026_12_10_120000_add_clinical_procedure_directions.php`
- `database/migrations/2026_12_11_120000_preserve_clinical_history_when_visit_item_removed.php`
- `database/migrations/2026_12_11_180000_add_clinical_lab_associations.php`
- `docs/clinical-treatment-history.md`
- `lang/en/clinical.php`
- `lang/ka/clinical.php`
- `resources/views/exports/clinical-history.blade.php`
- `resources/views/filament/clinical/association-audit.blade.php`
- `resources/views/filament/clinical/audit.blade.php`
- `resources/views/filament/clinical/details.blade.php`
- `resources/views/filament/clinical/odontogram.blade.php`
- `resources/views/filament/clinical/page.blade.php`
- `resources/views/filament/clinical/patient-change.blade.php`
- `resources/views/filament/clinical/patient-odontogram.blade.php`
- `resources/views/filament/clinical/summary.blade.php`
- `resources/views/filament/clinical/workspace.blade.php`
- `resources/views/filament/clinical/workspace.js`
- `routes/web.php`
- `scripts/clinical-preview.php`
- `tests/Feature/AuthorizationPhaseTwoTest.php`
- `tests/Feature/ClinicalHistoryExportTest.php`
- `tests/Feature/ClinicalTreatmentHistoryTest.php`
- `tests/Feature/HrSalaryNavigationTest.php`
- `tests/Feature/PhaseOneNavigationTest.php`
- `tests/Support/clinical-history-postgres.php`
- `tests/Support/clinical-workspace.cjs`

## Local procedure simplification and shared form update — 15 December 2026

Continued the existing uncommitted clinical implementation. The attachment contained the written request only; no reference image was present. The requested compact layout was implemented from those written requirements: no create/correction heading, balanced patient/doctor/date fields, two manual directions above the unchanged anatomical chart, collapsed orthopedic laboratory search, fields below the chart, right-aligned procedure submission, paired notes/recommendations and the existing sticky footer. Main and patient-profile actions still use the same form and details implementation.

New implant entries start with empty upper/lower quantities and derive their total. Optional tooth selection populates each jaw; manual quantities can exceed selected positions but cannot contradict them. Crown entries accept totals alone or partial jaw quantities; two supplied jaw quantities derive the total. Partial distributions and selected positions must fit the total without assigning an unknown jaw or arbitrary teeth. Denture entries require upper/lower/both and derive one/two constructions. Empty jaws are omitted from summaries. Existing JSON procedure details store the new values; **no new migration is required or applied**.

Only Zirconia, Temporary crown, Denture and Implant-supported denture appear for new orthopedic entries. Legacy procedure definitions remain available for correcting existing rows. Therapy is absent from manual creation; automatic Clinic/Israeli visit projection, historical manual therapy, Owner classification correction and inferred-classification export confirmation remain in place. Historical implant dimensions remain stored and can still appear when populated; their form controls remain absent.

Laboratory prefill maps zircon/PMMA to the corresponding new crown procedure. Other material requires an explicit procedure choice because the source does not identify a construction type. Original laboratory records have no authoritative jaw distribution; none is inferred. Totals account for multiple linked jobs, edited link totals must match procedure totals, and the existing confirmation, association audit, stage capacity and duplicate checks remain enforced. Corrected stale jaw quantities when changing directions and rejection of partial jaw/selected-tooth combinations that exceed the total. No source laboratory or financial rows are changed.

Changed files for this update (separate from the earlier uncommitted clinical/payroll work):

- `app/Support/ClinicalCatalog.php`
- `app/Support/ClinicalJawQuantities.php` (new)
- `app/Services/ClinicalRecordWriter.php`
- `app/Services/ClinicalHistoryPresentation.php`
- `app/Filament/Support/ClinicalRecordForm.php`
- `app/Filament/Support/ClinicalHistoryTable.php`
- `resources/views/filament/clinical/workspace.blade.php`
- `resources/views/filament/clinical/workspace.js`
- `resources/views/filament/clinical/summary.blade.php`
- `lang/ka/clinical.php`
- `lang/en/clinical.php`
- `tests/Feature/ClinicalJawQuantitiesTest.php` (new)
- `tests/Support/clinical-workspace.cjs`
- `tests/Support/clinical-preview-http.cjs`
- `docs/clinical-treatment-history.md`

Verification includes isolated SQLite-memory clinical, therapy, patient management, Owner/Assistant authorization and financial/payroll regressions; frontend workflow checks; and real local HTTP/Livewire creation, corrections, details, profile access, alias search, English confirmation and both PDF downloads. The HTTP fixture now saves all five new procedure types plus an extraction into the guarded synthetic preview. All 12 referenced CSS/JavaScript assets returned the correct content types. PHP syntax and `git diff --check` passed.

Final focused regression run: **168 tests / 1,161 assertions passed**. Frontend workflow checks passed, including blank initial jaws, derived totals, selected-position inconsistencies, partial crown distributions, denture jaws, legacy/therapy edits and multiple-job prefill. Evidence: ignored `storage/framework/testing/clinical-history/redesign-final.txt`, `jaw-tests-final.txt` and `redesign-http-final.txt`. Owner login: `local-preview-login-omitted` (local synthetic preview only).

Both new-procedure PDF samples were rendered and visually inspected: Georgian glyphs, English terminology, quantities, jaw breakdowns and the existing one-page design are correct. Samples are `output/pdf/clinical-jaw-quantities-ka.pdf` and `output/pdf/clinical-jaw-quantities-en.pdf`; rendered pages are under ignored `storage/framework/testing/clinical-history/jaw-rendered-{ka,en}/page-1.png`. The editable English confirmation workflow is unchanged and no external AI service is connected.

The browser access host remained unavailable. Actual browser layout, browser console errors and UI screenshots could not be verified; HTTP/Livewire and frontend checks do not substitute for the Owner's visual approval. No reference mockup image was available. Full-suite status remains as previously documented; this update claims only the focused regressions. Local preview stays at `http://127.0.0.1:8891/clinical-history` using the existing guarded synthetic database and server. No application database reset, integration, commit, push or deployment was performed. Await Owner visual feedback before any further layout work.

## Final UI and PDF refinements — 15 December 2026

This section supersedes the previous two-direction/manual-therapy restriction and partial-jaw entry behavior. The shared creation/correction form now restores all three equal-width directions, including manual Therapy, alongside automatic visit projection. The procedure selector keeps its accessible name and placeholder without a visible label; the general-position hint is removed. Implant and crown quantities use the same Total/Upper jaw/Lower jaw labels (Georgian total: `სულ`).

Implants, Zirconia crowns and Temporary crowns accept a manual total with both jaws blank. Either supplied jaw calculates the total; the total becomes editable again when both jaws are cleared. Drafts retain and restore the previous manual total, preventing silent loss while trying jaw entry. Tooth selection remains optional, no positions/distributions are invented, and positive integer/count consistency is validated in the client and writer. Existing historical partial distributions and their totals are preserved on unrelated corrections; changing the distribution explicitly recalculates it. Denture jaw requirements are unchanged. No data rewrite or migration is required.

The orthopedic laboratory disclosure now has one name search input (`სახელი, გვარი`) and pagination; calendar inputs and the extra search-mode button are removed. Results show patient name, linked profile birth date (or dash), treating doctor, work date, material/work, location, quantity and remaining quantity. Search covers first/last/full names, Latin spellings, stored laboratory display aliases and external laboratory names. Selected-doctor filtering stays active during every search; no selected doctor returns no jobs. Results sort by descending case date and ID. Birth dates are read only through the source's existing patient ID; identical names never establish identity. Linking still requires explicit confirmation and the existing association/capacity/duplicate safeguards. Original laboratory records are not modified.

The `zirconia` clinical identifier now displays `ცირკონის გვირგვინი` / `Zirconia crown` throughout shared forms, history, details and PDF exports. Laboratory material names and financial service/compensation terminology are unchanged.

Both PDF exports use exactly `Renome Stomatology`, preserve the existing logo/turquoise styling and show labeled clinic address/telephone beneath the brand. Contacts come from the existing ERP source `app/Support/TreatmentPlanDocument.php`: `თბილისი, ნავთლუღის 8ა` / `Tbilisi, 8a Navtlughi St.` and `+995 599 000 359`. No contact information was invented. Patient name, birth date or dash, history number, doctor name and date are labeled separately. Verified Latin names and the confirmed editable English translation preview are preserved. No external AI service is connected.

Changed files in this refinement:

- `app/Support/ClinicalJawQuantities.php`
- `app/Services/ClinicalRecordWriter.php`
- `app/Filament/Support/ClinicalRecordForm.php`
- `app/Services/ClinicalLaboratory.php`
- `app/Services/ClinicalHistoryExportService.php`
- `resources/views/filament/clinical/workspace.js`
- `resources/views/filament/clinical/workspace.blade.php`
- `resources/views/exports/clinical-history.blade.php`
- `lang/ka/clinical.php`
- `lang/en/clinical.php`
- `tests/Feature/ClinicalJawQuantitiesTest.php`
- `tests/Feature/ClinicalTreatmentHistoryTest.php`
- `tests/Feature/ClinicalRecordExportTest.php`
- `tests/Support/clinical-workspace.cjs`
- `tests/Support/clinical-preview-http.cjs`
- `docs/clinical-treatment-history.md`

Final regression result: **172 tests / 1,248 assertions passed** using guarded SQLite `:memory:` databases. Coverage includes manual/derived totals, blank jaws, correction/reopening, historical compatibility, laboratory identity/search/doctor filtering, manual/automatic therapy, both patient groups, duplicate prevention, Owner authorization and financial/payroll isolation. Node frontend workflow checks passed. Real local HTTP/Livewire tests passed for creation (manual totals, jaw totals and manual therapy), correction, alias search, shared details, record exports, profiles, Assistant denial and final Owner refresh; all 12 CSS/JavaScript assets passed. PHP syntax and `git diff --check` passed. Evidence: ignored `storage/framework/testing/clinical-history/refinement-final.txt` and `refinement-http.txt`.

Rendered and visually inspected one-page Georgian/English samples with contacts, birth date and dash cases, notes/recommendations and the new crown terminology. Patient samples: `output/pdf/clinical-final-refinements-ka.pdf` / `clinical-final-refinements-en.pdf`. Procedure samples: `output/pdf/clinical-final-procedures-ka.pdf` / `clinical-final-procedures-en.pdf`. Page renders are under ignored `storage/framework/testing/clinical-history/refined-rendered-{ka,en}` and `refined-jaw-rendered-{ka,en}`.

Remaining limitation: the browser helper could not start (`failed to start helper: ... path specified ... os error 3`), so actual browser layout, console errors and UI screenshots remain unverified. The existing local synthetic preview is refreshed and stays running at `http://127.0.0.1:8891/clinical-history`. Owner login: `local-preview-login-omitted`. No migrations, database resets, production changes, merge/pull/rebase, commit, push or deployment were performed. Await further Owner visual feedback.

## Optional manual clinical products — 15 December 2026

Implant placement now uses an optional text input labeled `იმპლანტის სისტემა`; sinus lift and augmentation use an optional `ძვლის შემცვლელი მასალა` text input. Existing field dimensions, quantity/date/side/location/notes controls and all other procedures are unchanged. Text is limited to 300 characters, can be saved/reopened/corrected/cleared and does not require catalog maintenance.

Existing catalog IDs and saved name snapshots remain on unchanged historical selections. Editing or clearing a product replaces that selection with text without deleting the original catalog entry or audit snapshots. Historical snapshot key ordering is preserved. Shared staged tables, expandable main/profile summaries, details and bilingual PDF exports display saved names; English export retains original product/system names even when identical text appears in translated clinical notes. No migration or database rewrite is required.

Changed files in this update:

- `app/Services/ClinicalRecordWriter.php`
- `app/Services/ClinicalRecordExport.php`
- `resources/views/filament/clinical/workspace.blade.php`
- `resources/views/filament/clinical/summary.blade.php`
- `lang/ka/clinical.php`
- `lang/en/clinical.php`
- `tests/Feature/ClinicalJawQuantitiesTest.php`
- `tests/Support/clinical-preview-http.cjs`
- `docs/clinical-treatment-history.md`

Live HTTP/Livewire checks saved a manually entered implant system and sinus-lift material, corrected the record, downloaded both languages, checked both patient groups and Assistant denial, loaded all 12 assets and refreshed the Owner page. Node workflow tests passed. Georgian and English samples were rendered and visually inspected: `output/pdf/clinical-manual-products-ka.pdf` and `output/pdf/clinical-manual-products-en.pdf`. Evidence is under ignored `storage/framework/testing/clinical-history/material-final.txt` and `material-http.txt`.

The prior browser-helper limitation remains: visual browser interaction and console inspection are unavailable. The existing preview stays running at `http://127.0.0.1:8891/clinical-history` with the previously provided Owner login link. No schema changes, production/application database resets, merge/pull/rebase, commit, push or deployment were performed. Existing authorization, audit and financial isolation remain unchanged.

Final regression result: **174 tests / 1,266 assertions passed** in isolated SQLite memory, including optional products, catalog compatibility, clinical authorization, therapy and financial/payroll isolation. PHP syntax, frontend workflow checks and git diff whitespace checks passed.

## Patient clinical export and readable corrections — 15 December 2026

The patient profile's existing history-export group now offers `ქართული — PDF` and `English — PDF`, both pointing to the clinical-history route. The Word/general patient-report links are removed from this action. The group uses the clinical Owner export policy. Both Clinic and Israeli patients use the canonical shared profile. Individual record PDF actions remain unchanged.

Full Georgian exports use the existing complete clinical-history reader and approved PDF template. Full English exports reuse the existing English preview and confirmed record exporter for every history entry, combining original clinical texts into one editable translation preview and requesting verified Latin patient/doctor spellings for each record. The complete-history fingerprint detects changes or added/removed entries before submission. Inferred/unreviewed or changed therapy sources still require Owner clinical confirmation before export. No financial source values or audit snapshots enter the document.

Correction-history presentation now filters initial creation events and technical-only updates without removing any audit rows. Actual changes display readable Georgian field labels, previous/new clinical values, date and author. Available association reasons are shown without internal record suffixes; historical corrections without a recorded reason explicitly say `მიზეზი არ არის მითითებული`. No reason is invented. Clinical product names, quantities, teeth, locations, dates, notes, recommendations, lab-link details and historical dimensions are formatted as text. Owner authorization remains enforced by the existing action/backend policies.

Changed files:

- `app/Filament/Resources/Patients/Pages/ViewPatient.php`
- `app/Http/Controllers/ClinicalHistoryExportController.php`
- `app/Services/ClinicalPatientExport.php` (new)
- `app/Services/ClinicalCorrectionPresentation.php` (new)
- `routes/web.php`
- `resources/views/exports/clinical-english-preview.blade.php`
- `resources/views/filament/clinical/audit.blade.php`
- `tests/Feature/ClinicalPatientExportCorrectionTest.php` (new)
- `tests/Feature/ClinicalHistoryExportTest.php`
- `tests/Support/clinical-preview-http.cjs`
- `docs/clinical-treatment-history.md`

Live localhost checks passed for both profile export language options, complete Georgian clinical PDF, full English confirmation preview, individual Georgian/English PDFs, record correction, Clinic/Israeli profile access, Assistant denial and final Owner refresh. The approved PDF renderer, logo, clinic contacts, clinical table and patient/doctor metadata remain shared. No migrations are required. The existing synthetic preview remains running at `http://127.0.0.1:8891/clinical-history`; Owner login remains `local-preview-login-omitted`.

Remaining limitations: historical corrections without a captured reason cannot supply one retrospectively; browser-helper access remains unavailable, so no browser console or visual UI verification is claimed. No database reset, production change, merge/pull/rebase, commit, push or deployment was performed.

Final verification: **177 tests / 1,300 assertions passed** using isolated SQLite memory. PHP syntax and git diff whitespace checks passed. Evidence: storage/framework/testing/clinical-history/patient-export-final.txt and patient-export-http.txt.

## Remaining UI issues and automatic English exports — 15 December 2026

Verified and corrected the rendered interface. Performed-treatment cells now render plain compact summaries without native details/summary elements or triangular markers. Row clicks still open the shared details modal. Correction history and edit use extra-small clock/pencil icon buttons with Georgian tooltips and the existing Owner gates. The duplicate date beside patient/doctor in the modal is removed; procedure dates remain in the table. The clinical doctor label is `ექიმი` / `Doctor`. The redundant Details disclosure is removed from the English preview.

English names resolve from saved Latin profile names first, then exact existing Latin first/last names. Missing names receive an editable suggestion from the existing Georgian transliterator and remain unconfirmed until the Owner submits. Confirmed names save to the existing patient Latin and doctor English first/last profile fields; no duplicate English-name column or migration is needed. Doctor fields already exist in the Doctor form and database. Full-history previews group inputs by unique doctor ID. Stored English doctor field length limits remain enforced. Product names retain their original spelling.

Individual and whole-history English GET requests generate the approved clinical PDF directly when names are verified/Latin and no Georgian clinical free text requires translation. Otherwise the existing editable confirmation form opens with populated names/suggestions and only one name field per unique doctor. Inferred/source-changed clinical treatments still require the existing Owner classification review; no inference is silently accepted. No AI service is connected. Only confirmed name metadata is saved; clinical records, audit snapshots and financial source values are preserved.

Actual local headless Chrome verification used the installed Chrome binary with an isolated profile through CDP (the Owner explicitly authorized local headless Chrome). Inspected screenshots for the main history, patient history, shared row-click modal, populated English preview and transliteration suggestion. Browser assertions verified no treatment expanders, icon-only correction actions, no top duplicate date, correct doctor label, populated patient/doctor names, one doctor input across repeated records, no redundant preview Details section, and HTTP 200 application/pdf for both individual and complete English exports. A dedicated additive synthetic fixture verified name confirmation/save followed by direct full-history export. No JavaScript runtime exceptions occurred during the exercised flows. The standard connected-browser helper remains unavailable; this did not prevent actual browser verification.

Evidence: ignored `storage/framework/testing/clinical-history/headless-final-verified.txt`, `headless-main.png`, `headless-profile.png`, `headless-details.png`, `headless-english-preview.png`, `headless-transliteration.png`, accompanying rendered HTML, `ui-http-final.txt`, `ui-final.txt` and `ui-names-final.txt`.

Regression results: **178 tests / 1,316 assertions passed**, including clinical forms, exports, corrections, authorization, therapy and financial/payroll isolation. An additional final name/export check passed **4 tests / 50 assertions**. HTTP/Livewire checks and assets passed. Browser runtime error list was empty. No new migration, application database reset, merge/pull/rebase, commit, push or deployment was performed. Preview remains running at `http://127.0.0.1:8891/clinical-history`; the existing Owner login link remains valid.

Changed files for this update:

- `app/Services/ClinicalExportNames.php` (new)
- `app/Services/ClinicalRecordExport.php`
- `app/Services/ClinicalPatientExport.php`
- `app/Http/Controllers/ClinicalRecordExportController.php`
- `app/Http/Controllers/ClinicalHistoryExportController.php`
- `app/Filament/Support/ClinicalHistoryTable.php`
- `resources/views/filament/clinical/summary.blade.php`
- `resources/views/filament/clinical/details.blade.php`
- `resources/views/exports/clinical-english-preview.blade.php`
- `lang/ka/clinical.php`
- `lang/en/clinical.php`
- `tests/Feature/ClinicalPatientExportCorrectionTest.php`
- `tests/Feature/ClinicalTreatmentHistoryTest.php`
- `tests/Support/clinical-preview-http.cjs`
- `tests/Support/clinical-headless.cjs` (new)
- `tests/Support/clinical-ui-fixture.php` (new; guarded additive synthetic fixture only)
- `docs/clinical-treatment-history.md`

No requested UI item remains unverified in the exercised headless flows. Screenshot review was at a 1440-pixel desktop viewport; additional responsive viewports were not part of this verification. Await Owner feedback before further layout changes.

## Individually authorized clinical employee accounts — 15 December 2026

Implemented a dedicated `clinical` ERP user role with an explicit `clinical_user_access` link. Doctors link to the existing Doctor; assistants link to the existing Employee and its existing `user_id` relationship. No separate patient/employee database or application was created. Account creation never duplicates the staff profile. Active identity, active user and explicit enabled access are all required. Existing Assistant/Administrator/laboratory permissions remain unchanged; legacy Assistant accounts do not automatically gain clinical access.

Owner doctor profiles and eligible assistant employee profiles now contain `მკურნალობის ისტორიის მართვის უფლება`. Its management dialog has an enable checkbox (new access defaults off), email and masked password. Blank passwords preserve the stored hash; new/reset passwords are hashed by Laravel. Email checks are case insensitive and duplicate accounts are blocked by unique user/person links. Existing ERP-linked employee accounts or conflicting user roles produce an Owner-review error; roles are never silently replaced. Confirmed clinical author IDs stay separate from selected treating-doctor IDs. Clinical users cannot change their author name or Owner-managed email in the self-security profile; password/security and logout remain available.

Access/credential changes rotate remember tokens and advance a session version. The login response stamps the version; persistent web/Livewire authorization rejects stale or disabled sessions, including old sessions after reenabling. Database sessions are also removed when that driver is configured. Disabling access leaves users, authorship, clinical records and audit history intact.

Restricted navigation has exactly Israeli Patients and Clinical Treatment History. Login ignores old intended financial URLs and lands on `/partner-patients`. Conditional Patient query scoping, patient/record policies, the clinical reader/writer, source-therapy queries, laboratory search/linking and a default-deny route/Livewire boundary restrict clinical users to Israeli patients. Financial/general profile reports and all unrelated routes are denied. Laboratory jobs must belong to linked Israeli profiles and the selected treating doctor. Clinical users can correct only their own saved records; Owner-only audit and inferred-classification review remain enforced. Saved corrections remain audited. Main and profile clinical tables share all forms/details/PDFs. The restricted profile shows identification, treating doctors and clinical history with Add/export actions. A custom header had been hiding profile actions; these now render explicitly.

Permission matrix:

| Capability | Owner | Enabled clinical doctor | Enabled clinical assistant |
| --- | --- | --- | --- |
| Israeli patient identification/history | Yes | Yes | Yes |
| Clinic-group patients | Yes | No | No |
| Create surgical/orthopedic/manual therapy records | Yes | Yes | Yes |
| Correct own clinical records | Yes | Yes | Yes |
| Correct another author's records / inferred classifications | Yes | No | No |
| Clinical correction audit | Yes | No | No |
| Individual/full Georgian and English clinical PDFs | Yes | Yes, existing medical confirmation requirements apply | Yes, same requirements |
| Clinical laboratory lookup/linking | Existing access | Israeli source + selected doctor | Same |
| Patient administration, original visits or lab-source edits | Existing access | No | No |
| Financial, payroll, HR, user management | Existing permissions | No | No |
| Grant/revoke clinical accounts | Yes | No | No |

Migration: `database/migrations/2026_12_15_230000_create_clinical_user_access.php` adds only the access-link table, unique relationships, enabled flag and session version. Applied only to the existing guarded synthetic preview SQLite database; tests use disposable SQLite memory. Existing application/production databases were not migrated or reset.

Verification: the broad clinical/authorization/patient/export/financial/payroll suite passed **204 tests / 2,492 assertions**. The final focused access/security suite passed **8 tests / 92 assertions**, including email/password authentication, password preservation/reset, default denial, conflicts, own/other-author permissions, Israeli scope, forged Clinic lab links, revocation/stale sessions and self-profile identity protection. One stale authorization-test expectation was corrected to retain the existing denial of clinical access for ordinary Administrator/Assistant accounts.

Actual headless Chrome checks covered Owner management dialogs on doctor/assistant profiles; separate doctor/assistant landing pages; exactly two navigation entries; readonly Israeli profiles with no financial summary/payment/merge controls; Add and own-record corrections through real Livewire requests; denied financial/user/doctor/Clinic URLs; and individual/full Georgian/English PDFs. Desktop screenshots are under ignored `storage/framework/testing/clinical-history/access-{clinical-doctor,clinical-assistant}-{landing,profile}.png`. Evidence: `access-delivery.txt`, `access-eight-tests.txt`, `access-browser-approved.txt`, `access-browser-full.txt` and `access-browser-login.txt` in that directory. The browser check found the generated Livewire update-path denial; the boundary now recognizes the generated update endpoint and validates each component's original path.

Local review links (synthetic accounts only; each switches the preview session):

- Owner: `local-preview-login-omitted`
- Clinical doctor: `local-preview-login-omitted`
- Clinical assistant: `local-preview-login-omitted`

The existing server remains at `http://127.0.0.1:8891`. No plaintext preview password is retained or published; the links provide review access. The Owner can set credentials through the staff profile dialogs. Account conflicts require explicit Owner review rather than automatic conversion. Inferred/source-changed medical records still require the existing Owner review before export. Browser verification used a desktop viewport; mobile layouts were not tested. No merge, pull, rebase, commit, push or deployment was performed.

Changed files for this update:

- New: `app/Models/ClinicalUserAccess.php`, `app/Services/ClinicalAccountManager.php`, `app/Http/Middleware/ClinicalUserBoundary.php`, `app/Filament/Support/ClinicalAccountAction.php`, the migration above, `tests/Feature/ClinicalEmployeeAccessTest.php`, `tests/Support/clinical-access-preview.php`, `tests/Support/clinical-access-browser.cjs`.
- Models/policies/access: `app/Models/User.php`, `app/Models/Patient.php`, `app/Policies/PatientPolicy.php`, `app/Policies/ClinicalRecordPolicy.php`, `app/Support/ClinicalFeatureAccess.php`, `app/Providers/AppServiceProvider.php`, `app/Providers/Filament/AdminPanelProvider.php`, `bootstrap/app.php`, `app/Http/Responses/LoginResponse.php`.
- Clinical services/forms: `app/Services/ClinicalHistoryReader.php`, `app/Services/ClinicalRecordWriter.php`, `app/Services/ClinicalLaboratory.php`, `app/Services/ClinicalTherapySources.php`, `app/Filament/Support/ClinicalRecordForm.php`, `app/Filament/Support/ClinicalHistoryTable.php`.
- Profiles/resources: `app/Filament/Resources/Doctors/Schemas/DoctorInfolist.php`, `app/Filament/Resources/Employees/Pages/ViewEmployee.php`, `resources/views/filament/resources/employees/view-employee.blade.php`, `app/Filament/Resources/Patients/PatientResource.php`, `app/Filament/Resources/Patients/Pages/ViewPatient.php`, `app/Filament/Resources/Patients/Schemas/PatientInfolist.php`, `app/Filament/Resources/Patients/Tables/PatientsTable.php`, `app/Filament/Resources/PartnerPatients/Tables/PartnerPatientsTable.php`, `app/Filament/Resources/Patients/RelationManagers/ClinicalHistoryRelationManager.php`, `resources/views/filament/clinical/patient-history-header.blade.php`, `app/Filament/Resources/Users/UserResource.php`.
- Preview/documentation/tests: `scripts/clinical-preview.php`, `tests/Feature/AuthorizationPhaseTwoTest.php`, `docs/clinical-treatment-history.md`.

Final browser authentication verification also passed: the Owner reset each synthetic account password through its actual doctor/assistant profile dialog, logged out, submitted the standard ERP email/password login form, and reached Israeli Patients with restricted navigation. Passwords were generated only in memory and discarded; no plaintext credentials were written or published. The same browser run created and corrected employee-authored records and downloaded individual/full PDFs in both languages. The patient-profile Add action and treating-doctor list were visually checked after their fixes.

## Selective patient clinical PDF export — 2026-12-15

The patient header and clinical history tab now share one export action. The modal has a compact Georgian/English selector and a scrollable record table using Filament checkboxes, matching the existing compensation visit selection controls. Period/from/until fields are removed from this modal. Rows show date, doctor, direction and performed treatment, newest first. All rows start selected; the header checkbox selects/deselects all and shows an intermediate state for partial selections. The selected count updates immediately. Export is disabled with no selection, with matching server validation.

Exports retain the approved clinical PDF template and individual-record exports. A selection includes manual surgery, orthopedics and therapy records plus projected automatic therapy visits. Selected entries alone contribute procedures, doctors, translated text, inference checks and English confirmation fingerprints. Unselected Georgian notes and inferred procedures cannot block an otherwise ready English export. Translation preview forms preserve the selected keys; changing the confirmed scope fails validation.

Every request revalidates the selection through the authorized patient-scoped clinical reader. Empty, duplicate, missing, foreign-patient or inaccessible keys are rejected. The modal redirects with a session-bound selection ticket rather than placing an extensive history in the URL; ticket patient identity is checked again. Owner and explicitly enabled clinical doctor/assistant accounts use the same action, while their existing patient restrictions remain enforced. No financial fields, audit data or new database tables are added.

Actual headless Chrome verification passed for Owner, clinical doctor and clinical assistant: default selection of all 11 synthetic rows, scrolling, absence of date-range fields, deselect-all with disabled PDF button, non-consecutive selection, single-record selection, select-all restoration, Georgian/English PDF responses, and an actual single-record English download through the modal's PDF button. Browser console/Alpine checks passed. Screenshots were inspected for Owner and assistant. Evidence: `storage/framework/testing/clinical-history/selection-browser.txt`, `selection-{owner,clinical-doctor,clinical-assistant}.png` and `selection-downloads/`.

The browser checks exposed two issues fixed before delivery: Filament's form-processing Alpine binding could override the empty-selection disabled state, and modal cleanup briefly cleared the selected array before checkbox bindings finished updating. The submit binding now preserves both conditions, and checkbox bindings handle that cleanup state.

Changed files for selective export:

- `app/Filament/Support/ClinicalHistoryExportAction.php` (new shared action).
- `app/Services/ClinicalExportSelection.php` (new authorized selection/row presentation).
- `resources/views/filament/clinical/export-selection.blade.php` (new record selection table).
- `app/Filament/Support/ClinicalHistoryTable.php` and `app/Filament/Resources/Patients/Pages/ViewPatient.php` (shared action integration).
- `app/Services/ClinicalPatientExport.php`, `app/Services/ClinicalHistoryExportService.php`, `app/Http/Controllers/ClinicalHistoryExportController.php` and `resources/views/exports/clinical-english-preview.blade.php` (selected export and confirmation scope).
- `tests/Feature/ClinicalSelectiveExportTest.php`, `tests/Support/clinical-selection-browser.cjs` and this document.

Focused regression verification passed **5 tests / 151 assertions**, covering both PDF languages, all three authorized roles, manually entered and automatic therapy, arbitrary/all selections, empty/duplicate/foreign selections, mismatched session tickets, selected-only translation/confirmation and scope tampering. Tests use isolated in-memory SQLite. No migrations or changes to existing clinical or financial records were required. Desktop headless Chrome was used; mobile rendering was not tested. Existing manual translation and clinical confirmation requirements remain unchanged. The guarded synthetic preview remains running at `http://127.0.0.1:8891`; the Owner review link above still works. No merge, pull, rebase, commit, push or deployment was performed.

The final combined clinical, authorization, patient-management, bilingual export, therapy, payroll and financial-isolation regression suite passed **210 tests / 2,646 assertions** (`storage/framework/testing/clinical-history/selection-final.txt`). The combined PDF tests exceeded the test process's default 128 MB memory limit; the successful run used `php -d memory_limit=512M`. Application configuration was not changed.
