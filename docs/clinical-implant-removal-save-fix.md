# Implant placement/removal Save regression

Investigated against deployed baseline `f22889d490927e71dec4e0be7a20c90f3a943145`, using a new synthetic SQLite database and actual localhost Laravel, Filament, Livewire and Chrome sessions. No production records were accessed.

## Confirmed cause

Both Owner and a restricted clinical account (Israeli-only access, own-record editing) reproduced the failure. Adding implant placement for 11 produced quantity 1. Adding implant removal for 21 staged a completed row **without quantity**. `syncToothQuantity()` handled other tooth procedures but omitted implant removal; `commit()` also omitted its required-quantity validation. The completed table showed `—` for removal quantity.

The real Save request reached Livewire. The pending-draft flag was false, there were no invalid native HTML controls or browser JavaScript exceptions, and authorization allowed the request. `ClinicalRecordWriter` correctly rejected the missing required implant-removal quantity. No record persisted. The response showed only a generic clinical-data error above the large tooth chart, without identifying the procedure or quantity field. A synthetic Owner had the same failure, so restricted permissions were not the cause. Shade/Cement fields were not implicated in the observed request.

The earlier draft-reset browser regression explicitly assigned removal quantity 1, masking this distinct failure. That assignment has now been removed.

## Minimal change

* Tooth selection initializes implant-removal quantity, including manual FDI entry and jaw/clear synchronization. Existing manual quantity entry and server bounds remain available.
* Add validates implantation/removal quantity before staging the row, using the existing positive-integer and maximum-100 rule.
* Server procedure validation adds the row number, procedure name and field to its existing error messages. Rules and authorization remain unchanged.
* Add/Edit Save presents server validation errors in a persistent notification and maps them to visible form fields. Patient-change and unfinished-draft guards also show their existing specific messages in persistent notifications, while continuing to reject Save.

No migration, financial change, laboratory change or automatic-closing change is needed.

## Verification

Real browser checks passed for both restricted clinical user and Owner:

1. Select an authorized Israeli patient and doctor; add placement 11 and removal 21 without entering quantity manually.
2. Click the actual Save button and capture Livewire requests/responses. Modal closes successfully.
3. Inspect the isolated database: both procedures, both quantities 1, correct author and creation audit.
4. Start a fresh authenticated session and click the rendered Edit button. Both saved procedures reopen with the expected teeth and quantities.
5. Forge a missing removal quantity for validation testing: Save remains blocked and a visible notification identifies Procedure 2, Implant removal and Quantity.
6. Restore the completed row, start a genuine unfinished procedure and click Save: the unfinished-draft warning is visible and Save is blocked.
7. No browser JavaScript exceptions occurred in the successful verification run.

Artifacts reside only under `storage/framework/testing/clinical-save-http/`: browser request/response evidence, screenshots and the synthetic database. The standalone browser fixture does not load the application's `.env`, requires its own database path, uses a random localhost login token and is not registered in production routes.

Focused automated regressions: 2 Owner/restricted cases (34 assertions), strengthened rendered draft-reset/save case (11 assertions), and existing focused FDI/date/laboratory JavaScript checks passed. The browser runner is `tests/Support/clinical-save-browser.cjs --verify` after fixture `setup`, `fresh`, and starting its localhost server as documented in the router header.

No commit, push or deployment performed.
