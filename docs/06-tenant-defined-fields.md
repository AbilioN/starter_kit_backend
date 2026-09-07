# Tenant-Defined Fields

**Created:** 2026-09-07 · **Branch:** `crm`

A tenant administrator invents a field, and it becomes a **real column on that
tenant's own database**, created by `ALTER TABLE` at runtime, with no migration
and no deploy. That is the only place in this product where DDL is issued
outside `database/migrations/` — before this feature there was not a single
`Schema::` call anywhere else, and the one raw DDL statement in the whole
application was `CREATE DATABASE` during tenant provisioning.

So there is no house convention to copy here. The rules below **are** the
convention, and every one of them exists because of something specific: a
constraint of the engine, an incident this codebase has already paid for, or a
failure mode that would be invisible until it was expensive. This document is
the reason each rule is there, so that a later change can tell a safety
property apart from an accident of style.

**A note on citations before anything else.** Until this file existed, source
code in this feature deferred to documents that are not in this repository —
`Types/SelectType.php`, `UpdateFieldDefinitionUseCase.php` and
`SaveAgendaVocabularyUseCase.php` all cited a `docs/19` that lives in the
coordinator folder one level up, which is not a git repo and does not travel
with a clone. **Those three now cite this file**, and nothing here points
outside `starter_kit_backend/`. If a new comment needs to defer to a design
decision, it belongs here rather than in a path a fresh clone cannot open.

---

## 1. The line

The whole feature rests on one test, applied column by column: **does any code
path branch on this thing's meaning?** If something in `app/` reads a value and
decides what to do next, that value belongs to the core and a tenant must not
be able to invent it. If nothing does, it is the tenant's.

Applied here the answer has three bands, and naming the third is what keeps the
line honest.

### Frozen — the core owns it

Each host writes its own list down in `reservedColumns()`, next to the reason,
so the frozen half of a table sits somewhere a reviewer reads rather than in
somebody's memory:

| Where | What | The code that branches on it |
|---|---|---|
| `appointments` | `starts_at`, `ends_at`, `all_day` | `scopeOverlapping()`, and the only compound index the table has |
| `appointments` | `appointment_type_id`, `appointment_status_id` | `BuildAgendaUseCase::counts()` |
| `appointments` | `assigned_admin_id` | the grouping axis |
| `appointments` | `location_lat` / `location_lng` | `scopeRoutable()`, `RouteFromHereAction` |
| `appointments` | `title` | `AddToCalendarAction` substitutes it into a third-party URL |
| `appointments` | `subject_type` / `subject_id` | the polymorphic subject |
| `users` | `email`, `password`, `remember_token` | login identity and credentials |
| `users` | `email_verified_at`, `last_seen_at`, `locale` | verification, the last-seen middleware, the first link of `SetLocale`'s cascade |

(`app/Domain/CustomFields/Hosts/AppointmentsHost.php:66-93`,
`app/Domain/CustomFields/Hosts/UsersHost.php:69-82`.)

That list can never be the only thing standing between a tenant and a dropped
`starts_at` — the prime directive in §2 makes that structurally impossible — so
it is documentation with teeth rather than a guard.

### Tenant-renamable core — the core owns the slot, the tenant owns the label

`appointment_types`, `appointment_statuses` and `roles` are rows precisely so a
rename is not a migration. But code branches on all three.

**The most instructive case is that the line runs THROUGH a row.** On an
appointment status, `label`, `color` and `position` are the tenant's;
`counts_as_confirmed` on the *same row* is frozen, because
`BuildAgendaUseCase` reads it to produce the "8 confirmed" sub-count the agenda
exists for (`app/Application/UseCases/Agenda/BuildAgendaUseCase.php:126`).

The frozen half is nevertheless **frozen in meaning, not in value**. A tenant
who cannot say "my `Contrato assinado` is a confirmed one" gets a status the
agenda's counts silently ignore, which is a worse product than no renaming at
all. So both flags are writable by the tenant and interpreted by the code —
the tenant assigns a meaning the code owns, and the code decides what that
meaning does
(`app/Application/UseCases/Agenda/SaveAgendaVocabularyUseCase.php:74-80`).

**Adaptable is not a property of a table. It is a property of a column.**

### Adaptable — the tenant owns it

The existence, handle (`num`), type and host of an extra column; its label,
help text and placeholder per locale; icon, `colour`, `colour_dark`, size;
which named slot it surfaces in; and which of *our* roles may see it, edit it,
or must fill it.

### What is never the tenant's, even here

`num` is allocated once and **never reused**, including after a retire
(`app/Application/UseCases/CustomField/CreateFieldDefinitionUseCase.php:148-156`).
Reusing one would silently hand a new field the old one's parked column, its
data and its audit history. The same reasoning freezes `slug` on a type or a
status: seeders, fixtures and any future import address these rows by handle,
and a handle that moves when somebody fixes a typo is not a handle.

This is also why `custom_field_definitions` has **no soft deletes**
(`app/Domain/CustomFields/CustomFieldStates.php:9-14`). A trashed row is
invisible to `max(num)` under the global scope while `unique(host, num)` still
sees it, so the first field created after any deletion would collide — forever,
with a 500 and no obvious cause. The lifecycle is an explicit `state` column
instead.

`is_filterable` deserves a note of its own, because it looks like a display
toggle and is not. It **chooses the column type** for `text` and spends an
index slot for every type — a tenant-set flag with structural consequences,
which is why it cannot be edited after creation (§7).

What it buys is in §8b: a real query parameter that hits the index. That is
worth saying because it was not true until 2026-09-07 — the flag was permanent,
it cost one of 48 index slots, the configuration screen said so out loud, and
nothing anywhere read it outside the schema planner. A structural decision a
tenant cannot undo, in exchange for a capability that did not exist.

---

## 2. The prime directive

> **The planner and the executor both refuse any column name that is not
> `/^cf_\d+$/`, and only ever rename one to `cf_<n>_retired_YYMMDD`.**

It is enforced twice, deliberately:

- `app/Domain/CustomFields/FieldSchemaPlanner.php:77` — before anything else
  looks at the name, so a definition row whose `column_name` was tampered with
  never reaches the SQL builder at all; it becomes a `REFUSE` intent with
  `REASON_ILLEGAL_COLUMN`.
- `app/Infrastructure/Services/MySqlSchemaReconciler.php:146` and `:155` —
  restated at the last possible moment, because `toSql()` is the one method in
  this product that interpolates an identifier into DDL. A third check,
  `quote()` at `:169`, refuses anything outside `[A-Za-z0-9_]`.

**That one regex is the entire blast radius of runtime DDL in this product.**
It is what makes "the reconciler dropped `appointments.starts_at`"
*structurally impossible* rather than carefully avoided, and it is what makes
drift detection trivially correct: an unexpected `cf_*` column is drift, and
every other column is invisible
(`MySqlSchemaIntrospector::unclaimedFieldColumns()`,
`app/Infrastructure/Services/MySqlSchemaIntrospector.php:55-64`).

**The duplication between planner and reconciler is the design, not debt.**
A future refactor that consolidates the two checks into one shared helper —
or that removes the "redundant" one in the reconciler because the planner
already caught it — is removing a belt from a buckle. The planner is pure and
testable and could one day be replaced; the reconciler is the thing holding the
string that goes into MySQL. They must both refuse, independently, in the same
commit and in every commit after it.

---

## 3. The statements, exactly

Every run opens by setting the metadata-lock wait on that session
(`MySqlSchemaReconciler.php:52`):

```sql
SET SESSION lock_wait_timeout = 10;
```

**`@@lock_wait_timeout` is 31,536,000 seconds on this server** — a full year,
MySQL's own default. Without this line, one `ALTER` sitting behind a single
long-open transaction would queue every subsequent read of the host table
behind it, indefinitely. Ten seconds turns a contended table into a failed
reconcile a tenant can retry instead of an outage nobody can attribute.

Then, one statement per intent (`MySqlSchemaReconciler.php:96-119`):

```sql
ALTER TABLE `appointments` ADD COLUMN `cf_7` VARCHAR(190) NULL, ALGORITHM=INSTANT;
ALTER TABLE `appointments` ADD INDEX `cf_7_idx` (`cf_7`), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE `appointments` DROP INDEX `cf_7_idx`, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE `appointments` RENAME COLUMN `cf_7` TO `cf_7_retired_260904`, ALGORITHM=INPLACE, LOCK=NONE;
```

**`ALGORITHM` and `LOCK` are always named, never left to MySQL.** If MySQL
cannot satisfy the named algorithm it errors, the definition becomes `failed`
with a readable reason, and nobody's agenda goes down while a table quietly
rebuilds. Left to the server, an `ALTER` that is instant on a small table is a
`COPY` on a large one — so the failure would appear only on the tenants who can
least afford it.

**`RENAME COLUMN` accepts `INPLACE` and never `INSTANT`.** MySQL 8's online-DDL
matrix lists renaming a column as Instant No / In Place Yes. Because this class
refuses to let MySQL downgrade the algorithm, naming `INSTANT` there would make
**every retire fail, one hundred per cent of the time** — loudly, which is the
right kind of wrong, but still every time. The first draft of this design named
`INSTANT`; the planner now carries the correction as a comment where the intent
is built (`FieldSchemaPlanner.php:189-193`) and the reconciler repeats it where
the SQL is (`MySqlSchemaReconciler.php:109-113`).

`INSTANT` on `ADD COLUMN` is genuine and is the point: it is what makes creating
a field a sub-second operation on a table with a million rows.

Each applied statement is written to the ledger **one at a time**, not batched
at the end: `apply()` hands the list up through an `$onApplied` callback after
every statement (`MySqlSchemaReconciler.php:70-79`) and
`ReconcileHostSchemaUseCase` persists it there. MySQL commits implicitly on DDL,
so a process killed halfway leaves real changes behind, and the ledger has to be
able to say which ones.

That was not true until 2026-09-07. The list was built incrementally in memory
and written once after the loop returned, and the `catch` never wrote it at all
— so `intents` said what was meant to happen, nothing said what did, and the run
an operator most needs to read was precisely the one that recorded nothing. It
is the mirror of the backup incident this codebase already paid 74 dead runs
for.

### Add, index, retire. Never drop, never narrow

The planner emits no `DROP COLUMN` and no narrowing type change, ever
(`FieldSchemaPlanner.php:28-35`). These columns hold tenant data. "The tenant
deleted a field by accident" has to be answerable with an `UPDATE` rather than
a restore — the same instinct as the backup rule that restores into a new
database instead of over the live one.

A shape change that already exists — the `VARCHAR`↔`TEXT` rewrite a
filterability toggle would need — is refused **by name** rather than attempted,
with `REASON_TYPE_CHANGE` and a `cost: 'rebuild'` marker
(`FieldSchemaPlanner.php:123-146`). It is `ALGORITHM=COPY`, minutes on a large
table, and in the narrowing direction either error 1406 under strict mode or
silent truncation without it. It gets its own reconciler mode with a pre-flight
row count, and until that exists the answer is a refusal a tenant can read.

Retiring is therefore a rename, and the retired column keeps its data
indefinitely.

### The real drop does not exist

Two docblocks and one route comment describe `fields:purge`, behind `--confirm`
and `--actor`, as the operator command that performs the actual `DROP COLUMN`:
`app/Http/Controllers/Api/Admin/CustomFieldController.php:196`,
`app/Application/UseCases/CustomField/UpdateFieldDefinitionUseCase.php:159`,
and `routes/api.php:278`.

**That command does not exist.** `app/Console/Commands/` declares eighteen
commands and exactly two of them are in this family — `fields:reconcile` and
`fields:seed-demo`. There is no purge, and there is no `fields:check` either
(§10). The consequence is concrete: retired columns accumulate against the
host's column budget and declared-row-byte budget forever, and nothing anywhere
— panel, API or CLI — can reclaim them. The comments read as a description of
something shipped. Either write the command or change the comments; leaving it
is how a ceiling gets hit by a tenant who did nothing wrong.

---

## 4. The compiled catalogue

One tenant's definitions are compiled into a PHP class specialised to them:

```
class  TenantFields\Compiled\Catalogue_{sha1(database)}_{definitionsVersion}_{generatorFingerprint}
file   storage/app/tenant-fields/{sha1(database)}/{version}_{fingerprint}.php
```

(`app/Infrastructure/CustomFields/CatalogueLoader.php:100-130`,
`app/Infrastructure/CustomFields/FieldCatalogueCompiler.php:41`.)

**Three name components, three independent invalidation axes.** They are not
three ways of saying the same thing; each one changes without the other two,
and any of them being missing produces a different, silent bug.

**The database hash** is the tenant discriminator. Redis and the filesystem are
shared by every tenant, and this codebase has already had cross-tenant cache
poisoning once. It is keyed on the database **name**, not on `tenants.id`, and
that is deliberate: `backup:restore` restores into a *new* database and then
flips `tenants.database_name`, so the name makes a restore a **cold** cache —
recompiled from the restored rows — where the tenant id would make it a
**stale** one, serving the pre-restore catalogue against post-restore data. It
is also the only discriminator available inside Horizon and the scheduler,
where `app('currentTenant')` is never bound. It is hashed because the value is
a MySQL name in production and an absolute `.sqlite` path under tests, and one
of those is not a class-name component (`CatalogueLoader.php:24-35`, `:268-271`).

**The definitions version** spans all three tables — definitions, labels and
role rules — because labels are compiled into the class, so a version derived
from the definition rows alone would let a tenant fix a Portuguese typo and
never see it change.

It is a hash of the normalised rows themselves, and the reason is an incident.
It began as `count(*)` plus `max(updated_at)`, which is the cheap version and
was wrong within an hour. Creating a field and then reconciling it flips its
state from `pending` to `live`, and on a fast machine both writes land in the
**same second**. `updated_at` is second-granular and the row count did not
change, so the version was identical, the compiled file was reused, and the
catalogue kept insisting the tenant had no readable columns while the column
sat there live. Hashing the rows makes that structurally impossible — if the
emitted class would differ, the name differs — and it removed three aggregate
queries per load (`CatalogueLoader.php:273-307`).

**The generator fingerprint** is in the class **name**, not merely in a cache
key, and this is the component people are most tempted to move. `horizon`,
`openai-listener` and `scheduler` are long-lived PHP processes, and a class
already loaded in one of them cannot be redefined. Putting the generator's
fingerprint only in a cache key leaves a worker executing last version's
emitted class until somebody restarts it. Because it is in the name, the window
where FPM runs the new generator and the workers still run the old one is
simply two valid classes (`FieldCatalogueCompiler.php:24-33`). The fingerprint
hashes file **contents** — the compiler, the reference catalogue and every
registered type class — never mtimes, because a bind-mounted checkout can have
any mtime it likes (`FieldCatalogueCompiler.php:219-237`).

### Under `storage/`, not tmpfs

`docker-compose.yml` bind-mounts `./storage:/var/www/storage` into **four**
services — `app` (line 19), `horizon` (line 102), `scheduler` (line 140) and
`openai-listener` (line 176). `/tmp` and `/dev/shm` are per-container, so
materialising the compiled class there would give those four containers four
divergent copies: a tenant edit made over HTTP invisible to the worker
rendering their export, which is the hardest bug in this feature to reproduce.

The file is written to a temporary name **in the same directory** and then
`rename()`d, because four containers may compile concurrently and a rename
within one filesystem is atomic — so a worker either sees no file or a complete
one, and never `require`s something half-written
(`CatalogueLoader.php:205-230`).

### The generated class extends the interpreter

`ReferenceFieldCatalogue` was written **first**, on purpose, and the compiled
class **extends** it and overrides only the methods whose answers can be
precomputed — currently `version()`, `columns()` and `desiredSchema()`
(`FieldCatalogueCompiler.php:83-108`). Everything else is inherited.

That has a practical consequence worth stating precisely: **adding a key to
`ReferenceFieldCatalogue::fields()` needs no change to the compiler.** `fields()`
is not overridden, so both implementations answer with the same code
(`app/Infrastructure/CustomFields/ReferenceFieldCatalogue.php:116-151`). It does
force a recompile — the generator fingerprint hashes that very file
(`FieldCatalogueCompiler.php:230`), so the class name changes — but that is the
safety mechanism rather than a cost: the new name is one no process has loaded,
which is exactly why a long-lived worker cannot serve the old shape.
Growing the emitted surface later is free by the same mechanism: a bigger
emitter has a different fingerprint, so it is a class nobody has loaded rather
than a redefinition nobody can perform.

A golden test asserts the two agree in every locale
(`tests/Unit/CustomFields/FieldCatalogueCompilerGoldenTest.php`). That test is
the only thing that makes a code generator safe to change six months from now,
and it can only exist because there is an interpreter to compare against —
which is why `ReferenceFieldCatalogue` is not scaffolding to be deleted once
the compiler works.

### `write()` prunes older files

Nothing ever deleted these. Every change to any definition, label, role rule or
lifecycle state produces a new version hash and therefore a new file, kept for
ever — 271 of them, 1.2 MB, after two days on one developer machine — and a
tenant restore orphans a whole directory at a stroke, because flipping
`tenants.database_name` changes the hash. The PHPUnit suite writes here too,
into the same `storage/app` tree the four containers serve from.

`write()` now calls `prune()`, which deletes every other `.php` in that
tenant's directory (`CatalogueLoader.php:229`, `:232-261`). Only the newest is
ever loaded, so an older file is unreachable by definition, and deleting one is
safe even mid-`require`: on Linux the inode survives the open handle, and a
process that already loaded the class holds it in memory — `load()` asks
`class_exists($fqcn, false)` before it ever touches the disk. Pruning failures
are swallowed on purpose; housekeeping must never take down the request that
just compiled a perfectly good catalogue.

### The fallback, and the reader it does not have

If a compiled class cannot be written or loaded, `CatalogueLoader` falls back to
`ReferenceFieldCatalogue` and logs a warning once per process
(`CatalogueLoader.php:113-129`). A silent fallback would turn "the generator
broke" into "the app is mysteriously slower".

`CatalogueLoader::hasFallenBack()` (`:133`) carries a docblock saying it is
"Read by the health check". **It is read by nothing.** There is no caller in
`app/`, `tests/`, `routes/` or `config/`, and `CheckSystemHealthUseCase` has no
`custom_fields` key at all. The warning in the log is currently the only signal.

---

## 5. Enforcement

There is no API Resource layer in this codebase and no base-controller
envelope, so there is no single place a response is shaped. "Remember to strip
the custom values" would therefore be a rule enforced by discipline across
every present and future call site. It is enforced structurally instead.

### `HasTenantFields::getHidden()` derives from attribute keys, by regex

Every `cf_*` attribute is hidden from serialisation, and the list is built by
regex over the attribute keys **actually present on the row** — not by asking
the catalogue (`app/Models/Concerns/HasTenantFields.php:52-75`).

That is the load-bearing choice. If it asked the catalogue, then a tenant whose
`custom_field_definitions` table has not been migrated yet, or a Horizon worker
whose catalogue failed to compile, or a restore that left schema and
definitions disagreeing, would all fall back to "hide nothing" — **failing open
on the one thing that must fail closed.**

The pattern is `/^cf_\d+(_retired_\d{6})?$/`, so retired columns stay hidden
for exactly as long as they exist. Retiring a field is not a decision to
publish what it held.

### Why that matters beyond serialisation

Two leaks are closed by that single override, and the second has no later fix:

1. `AppointmentController` returns the raw Eloquent model as `data` from
   `store()`, `update()` and `changeStatus()`, and `Appointment` declares no
   `$hidden` of its own.
2. **`HasAuditLog::logAudit()` strips `$hidden` before writing `oldValues` and
   `newValues`, and `audit_logs` is immutable by cross-cutting decision** — no
   delete, no update, not even for a super admin. Custom fields are exactly
   where a tenant puts a national ID or a medical note. Without this trait,
   those would be copied into a table nobody can ever clean.

### Writing goes through an explicit whitelist

`$fillable` on `Appointment` and `User` is a fixed list and `cf_*` columns are
invented at runtime, so `update(['cf_7' => 'x'])` silently discards the key and
answers 200 with nothing stored. `setTenantFieldValues()` is the only way
through, and it takes the allowed columns as a required argument, then applies
the `cf_` pattern again as a second belt
(`HasTenantFields.php:108-129`).

A `hidden` or `readonly` field arriving in a payload is **dropped and
reported**, never refused with a 422: a form loaded before an administrator
changed the rules must still be submittable, and a silent drop is the failure
mode this feature rejects everywhere else. The caller returns the dropped names
as `ignored_fields`
(`app/Http/Controllers/Api/Admin/AppointmentController.php:214-232`,
`app/Application/UseCases/Admin/UpdateUserUseCase.php:60-73`).

### The viewer is a required argument

`ProjectCustomFieldsUseCase` is the only thing that turns a stored custom value
into something a client sees, and the viewer is required on both `context()`
and `values()` — **a caller who forgets to think about who is asking does not
compile** (`app/Application/UseCases/CustomField/ProjectCustomFieldsUseCase.php:52`,
`:67`).

A hidden field is **omitted**, not nulled (`:134-154`). A null still says the
field exists, which is information a hidden field is not supposed to leak, and
it is what would make a filter on one an oracle.

`context()` travels once per response and `values()` once per row, joined on
`field`. A week view carries around a hundred appointments; merging the two
would repeat every label, icon and colour pair a hundred times. The value
record is deliberately small — `field`, `key`, `value`, `text`, plus `href`
when present — and everything about how a field *looks* lives on the descriptor
(`app/Application/DTOs/CustomField/FieldValueDto.php:23-47`,
`app/Application/DTOs/CustomField/FieldDescriptorDto.php:27-88`). It carries
both `value` and `text` because this product's second consumer is not a
browser: MySQL returns `DECIMAL` as a string, and a consumer forced to reparse
`1.234,50` has already lost the precision the `DECIMAL(14,4)` existed for.

### Deny-wins, over all assigned roles, regardless of `is_active`

`hidden`, `readonly` and `required` resolve with OR across the viewer's roles,
and the viewer's role list is **every assigned role including inactive ones**
(`app/Application/CustomFields/FieldViewerFactory.php:45-48`,
`app/Application/CustomFields/FieldViewer.php:77-84`).

This is the first inverted rule in a codebase where every existing check is
allow-wins, so here is the argument rather than an assumption.
`CheckAdminPermissionUseCase` ORs *grants* across roles and filters to active
ones, which is correct there: for a grant, dropping an inactive role is
fail-closed. These are *denials* and *obligations*, so the same filter would be
fail-**open** — deactivating the `support` role would remove its `hidden` rule
from resolution while the admin still holds the role, and the field would
become visible to exactly the people it was hidden from.

Most-permissive-wins would also be vacuously true over an **empty** role set,
and every freshly created admin holds zero roles until somebody assigns one.

### `is_super_admin` bypasses everything, which makes lazy tests vacuous

`FieldViewer::$bypass` is `is_super_admin`, and it short-circuits hidden,
readonly and the per-role half of required
(`FieldViewer.php:38-49`; the checks at `ProjectCustomFieldsUseCase.php:124`,
`:152`, `:177-178`). That is consistent with the rest of the stack — the admin
factory already returns a sudo admin for these people and
`AuthorizeActionUseCase` already returns early for them.

**The consequence must be repeated in every test file: a freshly provisioned
tenant's only admin is both `is_super_admin` and `is_tenant_owner`, so any
visibility test written against it passes vacuously.** A test that means to
prove masking has to create a non-super admin explicitly and assign it a role.

One exception is worth knowing. The field-level `is_required` flag applies to
**everyone, super admins included**, because it is not a permission denial — it
is the tenant saying this record is incomplete without it, and the tenant owner
*is* `is_super_admin`, so exempting bypass would exempt the very person who set
the rule (`app/Application/UseCases/CustomField/ValidateCustomFieldValuesUseCase.php:146-163`).

### What is not enforced

Masking is per **column**. There is no per-**row** scope anywhere: hiding `cf_4`
still leaves the appointment's title, its owner, its time and its address fully
visible to anyone holding `appointment-read`. When a row scope is built, it
belongs **in the projector**, next to the column rules, because that is the one
place every read already passes through; applied anywhere else it will be
bypassed by the next call site. The same rule reaches forward to export: an
export that does not go through the projector bypasses masking and dumps raw
columns. See `docs/07-crm-direction.md` §4.2.

There is also no viewer for an end user — `FieldViewerFactory` has only
`forAdmin()` — so a custom field describing a patient can never be shown to
that patient. And `FieldViewerFactory` must stay resolved per request and never
registered as a container singleton: on a long-lived Horizon worker it would
carry tenant A's admin into tenant B's job.

---

## 6. The save is not the DDL

`POST /api/admin/custom-fields` answers **202** with `state: pending` and
queues the reconcile
(`app/Http/Controllers/Api/Admin/CustomFieldController.php:100-132`).
`DELETE` does the same for a retire (`:198-213`).

**This can never be atomic, at any price.** MySQL 8 commits implicitly on DDL,
so the definition write and its `ALTER` cannot be one transaction however the
code is arranged. A `DB::transaction` wrapped around both would be a lie that
only the SQLite suite could confirm — which is precisely the shape of the
`notifications.notifiable_id` outage this project has already had, where a
green suite sat on top of a subsystem that had never worked in production.

Once that is true, running the `ALTER` inside the request buys nothing and
costs plenty: the panel's `ApiClient` abandons a request after 10 seconds, and
adding an index to a large `appointments` table takes longer than that.

So the write is fast and transactional, the field is born `pending`, and the
reconcile is a separate, queued, idempotent step. `dispatch()` is chained with
`->afterCommit()` because every queue connection in `config/queue.php` sets
`after_commit => false`; without it the job races the transaction that wrote
the rows it is about to read (`CustomFieldController.php:229-250`).

### The `schema` queue must stay listed in `config/horizon.php`

The job sets `$this->onQueue('schema')` in its constructor
(`app/Jobs/ReconcileTenantFieldSchema.php:96`), and `schema` is listed in the
sole supervisor's queue array (`config/horizon.php:38`), with a comment at
`:32-37` saying why.

**A job dispatched to a queue no supervisor consumes is never processed and
never fails.** The definition sits on `pending` for ever, with no failed job,
no exception and nothing in the ledger. `config/horizon.php` is read once at
boot, so adding or changing a queue also needs
`docker compose restart horizon`. Neither the `production` nor the `local`
environment block redefines `queue` (`config/horizon.php:50-63`), so both
inherit the four-queue list.

One correction to the job's own docblock while reading it: it says the queue is
separate from `default` "because these run longer than the 60-second timeout
the shared supervisor uses", but `schema` in fact shares `supervisor-1` and its
`'timeout' => 60` (`config/horizon.php:46`). What actually keeps a long
`ADD INDEX` alive is the job's own `public int $timeout = 600`
(`ReconcileTenantFieldSchema.php:68`), which Laravel prefers over the worker's
value. The separate queue name is still worth having; a separate supervisor
does not exist.

### `$maxExceptions = 1` plus `retryUntil()`, and never `$tries = 1`

This is the subtlest thing in the feature and the reasoning has to survive the
next person who "simplifies" it.

The rule being expressed has not changed: **a reconcile that threw must not be
run again**, because a retried `ALTER` against a table that is still rebuilding
is a second metadata lock on the busiest table the tenant has.
`public int $maxExceptions = 1` says exactly that — the worker counts *thrown
exceptions* per job uuid and fails on the first
(`ReconcileTenantFieldSchema.php:53`).

`$tries = 1` said it **wrongly**. `WithoutOverlapping` *releases* a job that
finds the lock held, and a released job is re-popped with `attempts + 1`
**having never run**. So with one try, the second reconcile was failed before
it executed a single statement. Creating two fields on the same host in quick
succession was enough: the second field stayed `pending` for ever, and because
`config/health.php:66` sets the `failed_jobs` threshold to zero, one tenant
clicking Save twice mailed and Slacked everyone — the precise outcome the
design exists to avoid.

`retryUntil()` replaces the attempt count, because the budget that matters here
is **time spent waiting for another reconcile to finish**, not a number of
pops. It returns twenty minutes, comfortably above the overlap lock's own
`expireAfter(600)`, so a duplicate outlives even a reconcile that runs to that
expiry rather than giving up while the first one is still legitimately working
(`ReconcileTenantFieldSchema.php:62-65`, `:99-113`). The worker checks
`retryUntil` first and skips the attempt ceiling entirely while it holds.

`expireAfter()` on the overlap lock is not optional either: without it, the
first reconcile killed mid-run wedges that tenant's host permanently, with no
way back but a Redis key nobody knows the name of.

### The lock key is captured at dispatch

It is built in the controller, from the tenant connection while it is still the
right one, and passed into the constructor
(`CustomFieldController.php:241-249`,
`ReconcileTenantFieldSchema.php:74-83`). Laravel builds the middleware pipe
list **before** any of it runs, so reading the database name inside
`middleware()` would read whatever the previous job left behind on that
long-lived worker — two tenants sharing one overlap lock, or one tenant taking
two.

### The ledger opens before anything that can throw

`CustomFieldReconcileRun::create()` is the first statement in the use case, and
**every path between it and the `catch` is inside the `try`** — including
resolving the host (`app/Application/UseCases/CustomField/ReconcileHostSchemaUseCase.php:38-68`).

That is a hard rule, not a style preference, and it has been broken in this
codebase twice in different directions. Once by a single line two lines above a
`try`, whose getter threw, leaving 74 dead backup runs reading `running` for a
week — a failure recorded as work in progress. And once here, on 2026-09-05,
when host resolution sat above the ledger write: a Horizon worker still holding
a registry from before `users` was registered threw twice, and the ledger
recorded **nothing** — a failure recorded as nothing at all, with the
definitions sitting on `pending` and no trace anywhere an operator would look.

The planned intents are also written **before** execution (`:93`). The
difference between `intents` and `applied` is exactly what a process killed
mid-`ALTER` leaves behind for whoever looks afterwards.

### A refusal is an outcome, not an exception

When the planner refuses — a ceiling, an unsupported type change — the run
itself completes and the **definition** carries the bad news, as a machine code
plus parameters so the panel translates it into the reader's language
(`ReconcileHostSchemaUseCase.php:128-205`, response shape at
`CustomFieldController.php:340-343`). Letting a ceiling breach bubble up would
put it in `failed_jobs`, where the alerting threshold is zero
(`config/health.php:66`), so one tenant's
misconfiguration would page everyone, forever.

States are derived from what the table looks like **now**, not from what the
plan intended, so a reconcile that half-succeeded still leaves every definition
describing reality. A `live` field whose column has vanished is demoted to
`missing` — the one schema-shaped thing detection is allowed to write, because
it stops the catalogue naming a column that does not exist. Bringing the
*column* back still needs a human.

### The ledger column is named `triggered_by`, via a second migration

`2026_09_04_000001_create_custom_field_tables.php:217` creates it as `trigger`,
and `2026_09_04_000003_rename_reconcile_run_trigger_column.php:36` renames it.
`TRIGGER` is a MySQL reserved word: Eloquent quotes identifiers so the
application never noticed, but the ledger exists to be read **by a human during
an incident**, and the first thing that human types is
`select host, trigger, status from custom_field_reconcile_runs;`, which answers
with a syntax error pointing at nothing. A separate migration was chosen over
editing `000001` because `000001` had already run against five tenants, and
rewriting an applied migration leaves the file and those databases permanently
disagreeing.

The practical consequence: application code reads only `triggered_by`
(`app/Models/CustomFieldReconcileRun.php:37`,
`ReconcileHostSchemaUseCase.php:58`), so **a tenant migrated to `000001` but
not `000003` fails every ledger write.**

---

## 7. The type set, as it stands today

Seven types are registered, by hand, in
`app/Providers/CustomFieldServiceProvider.php:63-73`. The registry is assembled
explicitly rather than discovered, for the same reason the host registry is:
nothing should become a storage decision a tenant can pick merely by existing in
a folder.

| Type | Column when filterable | Column when not | Filterable? | Declared row bytes |
|---|---|---|---|---|
| `text` | `VARCHAR(190)` | `TEXT` | yes | 762 / 12 |
| `textarea` | — | `MEDIUMTEXT` | **no** | 12 |
| `integer` | `INT` | `INT` | yes | 4 |
| `decimal` | `DECIMAL(14,4)` | `DECIMAL(14,4)` | yes | 8 |
| `date` | `DATE` | `DATE` | yes | 3 |
| `checkbox` | `TINYINT(1)` | `TINYINT(1)` | yes | 1 |
| `select` | `VARCHAR(64)` | `VARCHAR(64)` | yes | 258 |

(Byte costs from `app/Domain/CustomFields/ColumnSpec.php:37-48`; `TEXT`-family
columns store off-page and cost the row only a pointer.)

**`text` is the only type where `is_filterable` chooses the column type**, and
that is the decision the whole feature was built around
(`app/Domain/CustomFields/Types/TextType.php:33-43`). Twenty `VARCHAR(255)`
columns reach InnoDB's row-size ceiling and every insert starts failing; `TEXT`
costs almost nothing. So a field a tenant only ever *looks* at is cheap, and
only the ones they filter on spend row budget. Same field type to the tenant, a
different column underneath.

190 rather than 255 is chosen, not defaulted: MySQL's index limit is 3072 bytes
under utf8mb4, and 190 × 4 = 760, comfortably inside it.

**`textarea` refuses filtering at the type level**
(`Types/TextareaType.php:36-39`), and that refusal is the interesting one.
MySQL will not index a `MEDIUMTEXT` without a prefix length — error 1170 — and
SQLite has no equivalent, so a planner that offered filtering here would stay
green on the fast gate and fail in production. Refusing at the type means the
planner never gets the chance. `CreateCustomFieldRequest` also refuses the
combination at the door rather than silently ignoring it
(`app/Http/Requests/CustomField/CreateCustomFieldRequest.php:131-145`).

**`select` stores the option's key, never an auto-increment id**
(`Types/SelectType.php:34-40`). The options list is a tenant-editable JSON
column, so reordering it is a thing people do; a stored integer would silently
change what existing rows say. `VARCHAR(64)` because a key is a handle and the
readable form lives beside it, per locale. The options come from the tenant's
own `items` and **never from a table name** — letting a tenant write
`items: {"source": "admins", "label": "password"}` would be the read-side twin
of letting them name the table the reconciler will `ALTER`.

**`decimal` returns a string from `toMachineValue()`, and that is the point of
the type** (`Types/DecimalType.php:48-51`). MySQL hands back `DECIMAL` as a
string precisely so nothing rounds it; casting to float would throw away the
precision the column exists for.

**`checkbox` is not three-state collapsed to two.** `NULL` means "nobody has
answered", which is different from "no", and both the machine value and the
text keep that difference — a required checkbox that read unset as `false`
would report every unfilled record as a deliberate negative
(`Types/CheckboxType.php:8-16`).

### What `is_filterable` actually decides

Two things, and neither is a display toggle:

1. **The column type**, for `text` only.
2. **Whether an index is created**, for every type — and an index is what a
   ceiling is measured in (§9).

`wants_index` is the tenant's flag ANDed with what the column can actually take
(`ReferenceFieldCatalogue.php:107`), so a type that cannot be indexed never gets
an index promised for it.

This is why the flag **cannot be edited after creation**. `PATCH
/api/admin/custom-fields/{id}` accepts presentation only; the type and
`is_filterable` are not in the validated set, because both are a rebuild with
their own reconciler mode and their own pre-check, and taking them there would
smuggle the riskiest DDL in the feature in behind a label edit
(`CustomFieldController.php:134-189`). `items` **is** editable, deliberately:
adding a room or retiring a service is ordinary business change, and the column
is a `VARCHAR(64)` of keys either way.

---

## 8. Validation

Every `cf_` column is a real column with a real type, and this server runs
`STRICT_TRANS_TABLES`. A value the column will not take is therefore not a
quiet truncation — it is MySQL error 1406 or 1366, surfacing as a **500 with a
raw driver message**.

Before `ValidateCustomFieldValuesUseCase` existed, nothing anywhere checked a
custom value. `setTenantFieldValues()` checks *who* may write and never *what*.
That was survivable while `text` was the only type, because a `VARCHAR(190)` is
forgiving; it stopped being survivable the moment `integer`, `decimal`, `date`,
`checkbox` and `select` shipped, since every one of them rejects ordinary
mistyping at the database rather than at the door.

### The rules come from the type, and the type reads its own column

`FieldTypeInterface::validationRules()` **reads the number off the type's own
`columnSpec()` wherever the spec carries one** — `text` its length, `decimal`
its precision and scale, `select` its key length — so for those three the rule
and the column cannot drift apart. The other four (`integer`, `date`,
`checkbox`, `textarea`) are bounded by fixed limits of the engine's own types,
which are not in the spec and do not move.

The clearest example is `Types/TextType.php:62-76`, where the `max` is the
spec's own length in the filterable branch and `65535 / 4` in the `TEXT`
branch — because MySQL counts BYTES for a TEXT column while Laravel's `max`
counts characters, and utf8mb4 spends up to four bytes per character.

A rule set maintained separately eventually disagrees with the column, and the
disagreement is invisible until it is a 500 on somebody's Tuesday.

The rules are correspondingly specific about the engine: `date_format:Y-m-d`
rather than `date`, which accepts "tomorrow" and "next tuesday"
(`Types/DateType.php:79-85`); `min:-2147483648` / `max:2147483647` for a signed
`INT`, because out of range is error 1264 and a *silent clamp* on a non-strict
server (`Types/IntegerType.php:54-60`); and `decimal:0,4` for the money type,
because MySQL rounds a fifth decimal away silently
(`Types/DecimalType.php:69-79`).

### It runs BEFORE the record is created

`AppointmentController::store()` calls `validateCustomFields()` at line 98,
**above** `Appointment::create()` at line 100, with the reason written next to
it. The custom values are written *after* the row exists — they have to be, the
model needs an id — so validating afterwards would leave a real appointment
behind every time somebody mistyped a number, and the retry would produce a
duplicate. **A 422 must leave nothing.**

`UpdateUserUseCase` applies the same ordering for a different reason: the core
columns and the custom ones are two separate saves, so validating in the middle
would leave the name changed and the custom values rejected — one edit, half
applied (`app/Application/UseCases/Admin/UpdateUserUseCase.php:45-48`).

The `$partial` flag exists so a PATCH-shaped write does not fire `required` on
a field simply absent from the payload — a field the form never drew, because
this reader cannot see it or because the form predates it, must not make the
save impossible (`ValidateCustomFieldValuesUseCase.php:87-89`).

### The message names the tenant's own field

`Validator::setAttributeNames()` is the sanctioned answer to a tenant-invented
column having no home in `validation.php`'s static `attributes` map
(`ValidateCustomFieldValuesUseCase.php:118`, `:126`). Without it the message
reads "The cf 7 field must be an integer", which names a storage detail the
tenant has never seen. With it, it reads "Número do contrato must be a whole
number" — in the reader's language, because the label came out of the catalogue
at the current locale.

**This is also why no `FormRequest::messages()` override is added.** Nine of
them once existed in this codebase, six in English and two in Portuguese, and
they are why the API answered one session in two languages. Custom copy belongs
in `lang/<locale>/validation.php` under `custom`, in all four of pt/en/es/fr,
and only when it says something a rule cannot. The ban is honoured here rather
than dodged (`CreateCustomFieldRequest.php:11-18`).

### Requiredness is per viewer, and applied here rather than at the column

**Every `cf_` column is nullable by design** — a column added to a populated
table cannot be `NOT NULL` without a constant default, and a tenant may make a
field required next Tuesday while last Tuesday's rows have to survive that
(`MySqlSchemaReconciler.php:137-141`).

So "required" is a validation rule, resolved against *this reader's* roles,
deny-wins over all of them, matching the read side exactly
(`ValidateCustomFieldValuesUseCase.php:136-163`). When it applies, `required`
**replaces** `nullable` rather than joining it — the two are contradictory, and
Laravel resolves the contradiction by letting null through (`:107-108`).

### Two things refused at the door instead

`CreateCustomFieldRequest` closes the cases that cannot be repaired later. A
`pattern` must **compile** before it is stored (`:147-161`), because a pattern
that throws at match time would 422 every subsequent write on that host and the
only way out would be editing the row by hand. And a `select` option key is
bounded to `[A-Za-z0-9_-]` (`:78`), because a key carrying a comma would break
the `in:` rule the value validator builds from that very list.

---

## 8b. Filtering

`is_filterable` finally buys something. A list can be narrowed by a tenant's own
field through `?custom[cf_3]=…`, and the query hits the index the reconciler
created — verified against the live tenant, where `EXPLAIN` answers
`type=range key=cf_1_idx`.

`FilterByCustomFieldsUseCase` does the work in two halves, split so the first
can be reasoned about without a database:

- **`parse()`** turns the submitted array into constraints, refusing anything it
  cannot serve.
- **`apply()`** puts them on a query builder. Every column name it touches came
  out of the catalogue and has already matched `/^cf_\d+$/`, so no tenant string
  reaches the builder.

### An unknown filter and a hidden one get the same answer

A key this reader may not see answers **422, exactly as an invented key does** —
never 403. That is not politeness. `?custom[cf_9]=Smith` returning one row while
`?custom[cf_9]=Jones` returns none reads a hidden field's value without ever
putting it in a response, one guess at a time. Since the two cases must be
indistinguishable, the message names neither: it says only that the workspace
has no filterable field by that name, and it says it in the reader's own
language (`lang/{en,pt,es,fr}/validation.php`, under `custom.unknown_filter`).

### Filterable is checked twice, and so is the value

The definition's flag says the tenant asked for an index; the TYPE says whether
one is possible at all — `textarea` is `MEDIUMTEXT` and MySQL answers error 1170
to an index on it. Both must agree, or a query would scan a table the tenant was
told was indexed. `ProjectCustomFieldsUseCase::visibleFilterableFields()` is the
one place that decides, and the descriptor's `filterable` key is that same
answer shipped to the panel so the filter bar cannot offer an input the server
will refuse.

The VALUE is checked by the same rules a stored value is. Not pedantry:
`?custom[cf_2]=twelve` against an `INT` column is a comparison MySQL resolves by
casting the string to `0`, so the filter silently returns every row whose value
is zero. A refusal naming the tenant's own label is the honest answer.

### Prefix, not contains

`text` matches by prefix. `LIKE 'x%'` uses the index the tenant paid for;
`LIKE '%x%'` does not, so offering a contains search would quietly scan the
table — worse than not offering one, because the tenant would have no way to
tell. `date`, `integer` and `decimal` accept a `from`/`to` pair instead, because
"signed between March and June" and "worth over 5,000" are the questions
actually asked; equality on a date is nearly always the wrong tool.

An empty value REMOVES the constraint rather than matching the empty string.
That is the most common state of a filter bar, and getting it wrong would make
every screen show nothing until every box was filled.

---

## 9. The ceilings

`app/Domain/CustomFields/HostCeilings.php` carries four numbers, and **every
one of them is deliberately below the engine's own**. The reason is worth
stating: if a tenant is allowed to spend the last index slot or the last row
byte, the next thing that fails is a **core migration** — for that tenant only,
at deploy time, with an error that names MySQL rather than custom fields.
Refusing the tenant's 49th filterable field is a message somebody can act on;
refusing the platform's next migration is not.

| Ceiling | Default | Engine's own | Why this number |
|---|---|---|---|
| `maxSecondaryIndexes` | 48 (`:29`) — 24 on `users` | 64 per InnoDB table | The binding constraint, because "filterable" means "indexed" and `appointments` already spends 5 |
| `maxDeclaredRowBytes` | 40,000 (`:36`) | 65,535 declared | Counted across column *definitions*, not stored data; one utf8mb4 `VARCHAR(255)` costs 1,022 |
| `maxColumns` | 200 (`:39`) | 1017 | — |
| `maxRowVersions` | 48 (`:50`) | 64 | MySQL 8.0.29+ stops honouring `ALGORITHM=INSTANT` past this |

`UsersHost` halves the index budget to 24 (`Hosts/UsersHost.php:89`), because
`users` is the table every login, every token lookup and every chat participant
list reads — an index there is not the same purchase as an index on
`appointments`.

**Budgets are consumed as the plan is built, not checked against the starting
state** (`FieldSchemaPlanner.php:61-68`, and the decrements at `:112-114`,
`:151-155`). Otherwise a single save adding forty filterable fields would pass
forty individual checks and blow the ceiling once executed — the ceiling would
be a report rather than a limit.

The budget is also drawn on the configuration screen *before* the tenant types
anything (`CustomFieldController.php:287-292`), because someone who discovers a
limit by getting an error mid-save will not trust the feature again.

### `maxRowVersions` is the one nobody expects

MySQL 8.0.29+ refuses `ALGORITHM=INSTANT` once a table has accumulated 64 row
versions, and **only a full table rebuild resets the counter**. Refusing at 48
means the failure is a message about custom fields rather than a mysterious
`ALTER` that suddenly locks the agenda for minutes
(`FieldSchemaPlanner.php:261-268`).

It is read from `information_schema.INNODB_TABLES.TOTAL_ROW_VERSIONS` and
**not** from `INSTANT_COLS`, which is the column count prior to the first
instant `ADD` and reads 0 on every untouched table — a ceiling that would never
fire (`MySqlSchemaIntrospector.php:109-135`). A missing view returns 0 rather
than blocking reconciliation: it only means this particular ceiling cannot be
enforced, and MySQL's own error is then the backstop.

**Retiring a field does not give this budget back.** In the plan loop, a retire
increments only the *index* budget, and only when the column actually had an
index (`FieldSchemaPlanner.php:92-95`). It cannot return a column slot, row
bytes or a row version, because a retire is a `RENAME COLUMN` and the column is
still there — and the row-version counter is reset by nothing short of a
rebuild. Combined with the fact that `fields:purge` does not exist (§3), a
tenant who creates and retires fields repeatedly walks all three of those
ceilings in one direction only.

---

## 10. Testing

`docs/05-running-the-tests.md` covers the two runs and the `mysql-ddl` group in
general; this section is what is specific to this feature.

### The fast gate runs on SQLite, so column-type bugs are invisible to it

`php artisan test` uses `phpunit.xml`, which sets `DB_CONNECTION=sqlite`
(`phpunit.xml:28`). SQLite is loosely typed and accepts writes MySQL rejects —
the same difference that once hid a `notifications` table that had never worked
in production while the suite stayed green. Ten of the eleven custom-field
test classes run there.

That is not a compromise, because the design puts the decisions somewhere the
fast gate can reach them. **`FieldSchemaPlanner` is pure** — no database, no
container, no config, no driver (`FieldSchemaPlanner.php:9-14`) — so every
ceiling rule, the never-drop rule, the column-name allowlist and idempotence are
unit-tested with no engine at all
(`tests/Unit/CustomFields/FieldSchemaPlannerTest.php`, including
`test_nothing_is_ever_dropped` at `:241`). Only the SQL needs MySQL.

### The MySQL-only group

```bash
docker compose exec -T \
  -e DB_HOST=db \
  -e LANDLORD_DB_DATABASE=starter_kit_testing_landlord \
  -e TENANT_DB_DATABASE=starter_kit_testing_tenant \
  app vendor/bin/phpunit -c phpunit.mysql.xml --group=mysql-ddl
```

Exactly two classes are in that group:
`tests/Feature/CustomFields/SchemaReconcilerMySqlTest.php` (`#[Group('mysql-ddl')]`
at `:30`, `extends DdlTestCase` at `:31`) and
`tests/Feature/System/DdlHarnessTest.php:19-20`. They prove the things only a
real engine can: the exact stored `column_type`, error 1170 when an index is
attempted on `TEXT`, error 1406 under strict mode, that the retire rename
actually runs and keeps the data, that reconciling twice emits nothing against
`information_schema`, and that the ceiling produces *our* message rather than
MySQL's.

They self-skip under the fast run via `tests/Concerns/RequiresMySql.php:26-31`,
rather than exercising a SQLite code path production never executes — there is
deliberately no SQLite reconciler for the same reason
(`MySqlSchemaReconciler::assertUsable()`, `:31-44`).

`MySqlSchemaReconciler` also carries a runtime seatbelt for the suite: it
refuses to run DDL against the shared testing tenant database
(`:190-205`), because MySQL commits implicitly on DDL and an escaped `ALTER`
would stay for every later test in the process — with the symptom appearing as
a hundred unrelated failures downstream.

### The blind spots, stated rather than papered over

Three properties of this feature are exercised by **no test in either gate**,
and each one is invisible for a structural reason:

- **Cache coherency across processes, and the multi-container fingerprint.**
  Both configs force `CACHE_STORE=array` (`phpunit.xml:27`,
  `phpunit.mysql.xml:27`), so every test has a private in-process cache. The
  four-container divergence the `storage/` decision exists to prevent cannot be
  reproduced.
- **Cross-tenant key collision.** `actingAsTenant()`
  (`tests/TenantTestCase.php:279-286`) sets each tenant's `database_name` to the
  connection's *already configured* database, so **every tenant in the suite
  points at one physical schema**. That is deliberate — it keeps the
  `RefreshDatabase` transaction alive — but it means no test can prove that one
  tenant's compiled catalogue or `cf_*` columns stay out of another's.
  `tests/DdlTestCase.php` is the only thing that escapes it, by creating its own
  `sk_ddl_<uniqid>` database per test.
- **The 202-and-`pending` contract, and the `schema` queue.** Both configs set
  `QUEUE_CONNECTION=sync` (`phpunit.xml:45`, `phpunit.mysql.xml:63`), so
  `ReconcileTenantFieldSchema` never reaches a queue. `CustomFieldEndpointTest`
  asserts the *dispatch* with `Bus::fake()`; nothing asserts that a supervisor
  consumes `schema`, and nothing exercises `WithoutOverlapping` releasing a
  blocked job — which is the exact path the `$tries = 1` bug lived on.

These are covered by scripted manual checks instead: the four-container `ls` of
`storage/app/tenant-fields/`, a queue-stopped drill, and a hand-dropped-column
drill.

---

## 11. Operating it

### What exists

```bash
php artisan tenant:migrate
# The four tables, the two permission slugs, and the triggered_by rename.

php artisan fields:reconcile --tenant=X --host=appointments --pretend
# Plan and report; opens no ledger row and runs no DDL.

php artisan fields:reconcile --tenant=X
# Make it so. Idempotent — safe to run twice; a second run emits nothing.

php artisan fields:seed-demo --tenant=X
# A real demo field on appointments, column included. Refuses outside
# local/staging without --force.

docker compose restart horizon
# After any change to config/horizon.php, which is read once at boot.
```

Both commands take `--tenant=` (one subdomain, or every tenant otherwise);
`fields:reconcile` also takes `--host=` and `--pretend`
(`app/Console/Commands/ReconcileFieldsCommand.php:24-27`,
`app/Console/Commands/SeedDemoCustomFieldsCommand.php:26-28`). Neither accepts
`--actor`, despite the purge docblocks describing one.

**`fields:reconcile` is never scheduled, and that is deliberate.**
`routes/console.php` schedules six commands and none of them is a fields
command. A repairer on a schedule fixes the symptom every night and nobody ever
learns that a restore, a failed job or a bad deploy caused the drift. Detection
belongs on a schedule; repair is typed by a person.

### What the design names and does not provide

| Named as | Named where | Status |
|---|---|---|
| `fields:purge`, behind `--confirm` and `--actor` | `CustomFieldController.php:196`, `UpdateFieldDefinitionUseCase.php:159`, `routes/api.php:278` | **does not exist** |
| `fields:check` (drift detection) | nowhere in the repo — the gap is real, the name is not | **does not exist** |
| a `custom_fields` key in `GET /api/health/ready` | `CatalogueLoader::hasFallenBack()`'s docblock implies a reader | **does not exist**; `hasFallenBack()` has no caller anywhere |

The consequence of the first has already been spelled out in §3. The
consequence of the second and third together is that **the only signal a
tenant's schema has drifted, or that a container has degraded to the
interpreter, is a log line nobody is watching for.** Since anything reported as
`degraded` or `down` in the health payload is dispatched to alerting for free,
adding the third is the cheapest of the three to build.

### The lifecycle, for reading a stuck definition

| State | Meaning |
|---|---|
| `pending` | Written; the column does not exist yet |
| `live` | The column exists and matches. **The only readable state** |
| `retiring` | Rename-away and index-drop planned or in flight |
| `retired` | Column parked as `cf_<n>_retired_YYMMDD`; the data is still there |
| `purged` | Column actually dropped by an operator — unreachable today |
| `failed` | The reconcile refused; `state_error_code` says why, translatably |
| `missing` | The column vanished — a restore predating the field, or a `mysql` prompt |

(`app/Domain/CustomFields/CustomFieldStates.php:15-67`.)

Only `pending`, `live` and `failed` count against `limits.max_custom_fields`.
Definitions are never deleted, so counting all of them would let a field
retired last year permanently occupy a slot the tenant is still paying for.

Retiring a `pending` field is **refused outright**: its column was never
created, so there is nothing to rename, and retiring it would leave a row the
planner revisits forever looking for a column that does not exist. A `failed` or
`missing` one **is** retirable, and that is not a loosening — it closes a trap.
A failed definition still spends quota, so before this a field whose reconcile
failed (because the index budget was gone, say) was a permanent charge against
a paid quota with no interface anywhere that could release it
(`UpdateFieldDefinitionUseCase.php:161-198`).

### Two things about the environment

`docker/mysql/my.cnf` sets `general_log = 1` to a file inside the data volume,
so every `ALTER` this feature emits is written to an unrotated plaintext log.
An empty plan emits nothing and `--pretend` writes no DDL, so the volume stays
small — but it is a real "the disk filled up" path nobody would attribute to
this feature three months later. Turning it off is recommended.

The feature flags `features.custom_fields_appointments` and
`features.custom_fields_users` gate the two hosts
(`AppointmentsHost.php:44-47`, `UsersHost.php:48-51`). **Absence means ON**, and
that is correct — a tenant provisioned before the feature existed has no such
row, and defaulting it off would take the feature from everyone who predates it
(`CustomFieldController.php:257-274`). But neither key is written by
`SettingSeeder`, by any subscription plan, or by the GodAdmin plan form, so
there is currently no operator surface that can turn either **off**. A switched-
off feature answers 403 with a machine-readable code rather than an empty list —
the `features.ai_agent` lesson, where a silent skip made the AI chat look broken
for three days.
