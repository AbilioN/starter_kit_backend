# Import and export (CRM Phase 3)

Shipped 2026-12-09. Plan: root `docs/25-crm-roadmap.md` §Phase 3; record:
root `roadmap.md` §4.20.

A tenant administrator brings records in from a spreadsheet (users,
appointments or contacts — the last added 2026-12-09 with root `docs/27`
Step 1), checks the file before anything is written, imports it, and can
undo the whole import in one click. They can also export the same entities,
choosing columns and filters, as a password-protected zip that holds only what
they may read.

## The flow

```
POST /api/admin/imports            upload (CSV/TXT/XLSX)     -> analysing
  AnalyseImportJob                 header + JSONL working copy -> mapping
POST /api/admin/imports/{id}/dry-run   mapping + options     -> validating
  ProcessImportChunkJob(dry) × N   verdict per line           -> validated
POST /api/admin/imports/{id}/run                             -> importing
  ProcessImportChunkJob(real) × N  one transaction per line   -> completed
POST /api/admin/imports/{id}/undo                            -> undoing
  UndoImportChunkJob × N           removed / kept / gone      -> undone

POST /api/admin/exports            columns, filters, format, password
  BuildExportChunkJob × N          id snapshot, then rows     -> ready
GET  /api/admin/exports/{id}/download                         (owner only)
```

Code: `app/Application/DataTransfer/` (hosts, parser, evaluator, targets,
audit), `app/Application/UseCases/DataTransfer/` (one use case per step),
`app/Infrastructure/DataTransfer/` (storage, reader, writer, JSONL),
`app/Jobs/DataTransfer/`. Tables, tenant-side: `data_imports`,
`data_import_lines`, `data_exports`. Permissions: `data-import`, `data-export`
(granted to `super-admin` and `admin` by migration), always **together with**
the entity's own slug — `user-create`/`appointment-create` to import,
`user-delete`/`appointment-delete` to undo, `user-read`/`appointment-read` to
export.

A new importable entity is one class implementing `TransferHostInterface`,
registered in `TransferHostRegistry`.

## Rules that are load-bearing

**1. An export goes through the projector, and a row the reader cannot read is
left out.** Native columns come only from the host's `exportColumns()`; every
other column (a custom field) comes from `ProjectCustomFieldsUseCase::values()`
for that viewer — never from the raw `cf_*` attribute, so a field hidden from
the reader's role is absent even if its name is requested (it is also refused
at validation). Rows are scoped with `scopeReadable()` when the ids are
snapshotted and checked again with `readable()` as each chunk is written. The
number of matching rows left out is stored as `withheld_count` and shown:
"exported 3, 2 left out because you cannot read them" is honest, a silently
short file is not.

**2. The password is never stored.** It travels inside the encrypted job
payload (`ShouldBeEncrypted`, i.e. APP_KEY in Redis), is used to write an
AES-256 zip, and is gone when the job ends. Not in `data_exports`, not in the
audit log, not in a log line. The plaintext sheet is deleted in a `finally`.
A lost password means exporting again — there is nothing to recover.

**3. Every export and every download is audited** (`export.created`,
`export.downloaded`: columns, filters, rows, withheld, sha256) — the roadmap
calls each one a data-loss event. Imports write `import.completed` and
`import.undone`; the records themselves are audited by `HasAuditLog` as
written by the person who imported them.

**4. The jobs run as the person who started them** (`ActAsAdmin`): the audit
trail, `created_by_admin_id`, the appointment's status history and the plan
check all name a human. During a support session the operator rides along on a
transient token, exactly as on an ordinary request, so the trail never says a
tenant's admin did what an operator did.

**5. Every chunk finishes well inside Horizon's `retry_after`.** 500 rows per
chunk, `timeout` 80 s against `retry_after` 90 s, 3 tries. A chunk is safe to
run twice: each line's verdict is unique on `(import_id, run, line)`, and a
real run skips lines already done. Each chain carries a `run_token`; a job
whose token is stale (the import was re-checked or undone meanwhile) does
nothing. State changes are conditional updates (`WHERE state IN (...)`), so
two clicks on "import" produce one import and a 409.

**6. The `data-transfer` queue must stay listed in `config/horizon.php`.** A
queue nobody listens to is never processed and never fails — the import sits
in `analysing` forever. Same trap as the `schema` queue.

**7. The dry run and the import share one evaluation.** `ImportRowEvaluator`
and the host's `evaluate()` produce the verdict in both runs; the real run
re-evaluates each line rather than trusting the dry run, because the tenant's
data may have changed in between (someone registered that e-mail since). A
dry run that disagreed with the import would be a promise the product breaks.

**8. Undo removes only what nobody has touched since.** A user who signed in,
holds a token, is in a chat, or was edited after the import is kept; an
appointment edited since is kept; a contact edited since, given a deal, with
activity logged, or linked to a portal user is kept. The rest is removed:
appointments and contacts soft-deleted (like a delete from their screens),
users **force-deleted** — the e-mail column is unique, and a soft-deleted row
would block re-importing the corrected file. The result is counted as
removed / kept / gone.

**9. Imports create; they never update.** No upsert by e-mail or by any key:
an existing e-mail is a line error. Updating existing records from a file is a
different feature with a different blast radius, and was not asked for.

## Smaller decisions

- **Users are created verified and e-mailed nothing.** The administrator
  vouches for the address. Their password is a random secret nobody knows
  (one bcrypt hash per chunk, since nobody can ever use it); they set one
  through "forgot password". `max_users` is checked per row, and the dry run
  warns when the file would go past the plan.
- **Appointments accept names, not ids**: type and status by label or slug
  (accents and case ignored, retired ones refused), the assignee by e-mail or
  by an unambiguous name. Type and status can instead be one value for every
  row. A date without a time is an all-day appointment; a start without an
  end lasts the duration column, else what its type usually lasts, else an
  hour.
- **Contacts are not de-duplicated.** Their e-mail is not unique (two people
  share a family address; a venue's enquiries arrive from the same agency), so
  an existing e-mail is not a line error the way it is for users. Only `name`
  is required; the phone is stored as digits with an optional leading `+`, and
  a cell with no digit at all is refused. The source is recorded as `import`.
  Exported rows follow the contacts row rule (assigned to the reader, or
  unassigned and created by them, unless `contact-read-all`); the rest are
  counted in `withheld_count`, as for appointments.
- **Cells are read as the file means them.** `CellParser` takes a date order
  (dmy/mdy/ymd) and a decimal separator, defaulted from the reader's
  language; it reads ISO dates, typed XLSX dates and Excel serial numbers;
  `31/02` is refused rather than rolled into March, and `1,234.5` under a
  comma separator is refused rather than misread.
- **CSV gets a BOM and formula escaping** (`=`, `+`, `-`, `@` prefixed with
  `'`); XLSX cells are typed, so they need neither. CSV input: the delimiter
  and the encoding (UTF-8, Windows-1252, UTF-16 BOM) are detected — Excel set
  to Portuguese writes `;` and Windows-1252.
- **Files live under `storage/app/private/data-transfer/<tenant database>/`.**
  The upload is deleted once analysed (a JSONL working copy replaces it); the
  working copy when the import completes; an export after 24 h.
  `data-transfer:prune` (hourly) expires exports, expires imports abandoned
  for 7 days, and fails a step stuck for 30 minutes.
- **Limits** (`config/data_transfer.php`): 20 MB, 50 000 rows, 200 columns per
  import, only the first sheet; 100 000 rows per export. nginx's body limit is
  25 MB (`docker/nginx/conf.d/app.conf`) — its 1 MB default refused every real
  spreadsheet before PHP saw it.
- **Who sees what**: the import history is shared (a colleague can undo a bad
  import); an import's contents and its mapping are its uploader's (and super
  admins'). An export is its requester's alone — another super admin gets a
  404.

## The AES zip, in practice

Windows Explorer and the macOS Archive Utility cannot open an AES-encrypted
zip. 7-Zip, PeaZip and WinRAR (Windows) and Keka (macOS) can, and the panel
says so next to the password field. The alternative — ZipCrypto, which every
tool opens — is broken encryption, and a password that protects nothing would
be worse than none.

## Tests

`tests/Unit/DataTransfer/CellParserTest.php`,
`tests/Feature/DataTransfer/ImportTest.php` and `ExportTest.php` (24 tests).
They also pass on MySQL (`phpunit.mysql.xml`), with one caveat: three of them
add `cf_*` columns by hand, and on MySQL that ALTER commits the test's
transaction, so they pass when run alone and poison the tests after them — the
same pre-existing problem `tests/Feature/CustomFields/*` has (see
`docs/05-running-the-tests.md`, "The `mysql-ddl` group"). The panel has
`tests/e2e/data-transfer.spec.ts`.
