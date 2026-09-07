# What this backend is becoming

**Created:** 2026-09-07 · **Branch:** `crm`

This repository shipped as a generic BtoB starter kit and is being turned into
a CRM product. That is not a rename. It changes what a tenant is allowed to
configure, which means it changes what the backend must treat as data and what
it must keep frozen in code, and several subsystems here are half-built along
exactly that line. This document is the backend's own copy of the direction:
the premise, the rules the code already enforces without explaining them, an
honest state of play, and the gaps that sit across the path from a lead
arriving to an invoice going out.

**A warning about citations before anything else.** Source files in this repo
cite `docs/11`, `docs/12`, `docs/15`, `docs/18`, `docs/19` and `docs/20` — see
`app/Domain/AgentTools/AgentToolInterface.php:17`,
`app/Providers/AgentToolServiceProvider.php:23`,
`database/migrations/tenant/2026_09_04_000001_create_custom_field_tables.php:10`
and a dozen others. **None of those documents exist in this repository.** They
live in the coordinator folder one level up, which is not a git repo and does
not travel with a clone. Treat every such reference as a dead link and read the
code instead. This document deliberately cites nothing outside
`starter_kit_backend/`.

---

## 1. The premise

One deployment serves several verticals — a clinic, an installer, a legal
practice, a property manager — and they differ mostly in their **nouns**. A
clinic books a Consulta with a patient; an installer books a Visita Técnica at
an address; a practice books a Hearing for a matter. Underneath, all four are
the same shape: something happens, at a time, at a place, owned by somebody,
in some state.

The bet is that this can be served **without a schema fork per customer**.
There is no `if ($tenant === 'clinic')` anywhere, and there must never be one.
What differs between verticals is expressed three ways, in increasing cost:

1. **Rows the tenant owns** — `appointment_types` and `appointment_statuses`
   are tables, not enums, precisely so a vertical can add a member without a
   migration
   (`database/migrations/tenant/2026_08_29_000002_create_appointment_types_table.php:14`).
2. **Columns the tenant invents** — a custom field becomes a real `cf_<n>`
   column on that tenant's own database by runtime DDL, with no deploy.
3. **A new entity** — the fork point, and the expensive one. Reaching for it is
   a signal that the first two were the wrong tool, not that they failed.

### The rule that holds it together

**A tenant renames a member of a set. It never invents the concept.**

`SaveAgendaVocabularyUseCase` is where this is enforced, and its shape is the
one to copy. On an appointment status, `label`, `color` and `position` belong
to the tenant. `counts_as_confirmed` and `is_final` do not — code branches on
them, `BuildAgendaUseCase::counts()` reads the first and status transitions read
the second. But the frozen half is **frozen in meaning, not in value**: a
tenant that cannot say "my `Contrato assinado` is a confirmed one" gets a status
the agenda's counts silently ignore, which is a worse product than no renaming
at all. So the flags are **declarations the tenant makes and the code
interprets** — the tenant assigns a meaning the code owns, and the code decides
what that meaning does
(`app/Application/UseCases/Agenda/SaveAgendaVocabularyUseCase.php:53-85`).

`is_filterable` on a custom field is the same shape: a tenant-set flag with
structural consequences, because filterability chooses the column type and
spends an index slot rather than toggling a control.

The generalisation, and it is the sentence to build against: **a parameter may
change what is shown, what is required, or what is allowed — never what a value
means.** The moment a setting changes semantics you have built a programming
language with no debugger.

### What is never the tenant's

`slug` on a type or a status is generated once from the first label and never
again (`SaveAgendaVocabularyUseCase.php:48`), because seeders, fixtures and any
future import address these rows by slug, and a handle that moves when somebody
fixes a typo is not a handle. `num` on a custom field is frozen for the same
reason, and the column name derived from it is the entire blast radius of the
one piece of runtime DDL in the product: both the planner and the executor
refuse any name that is not `/^cf_\d+$/` and only ever rename one to
`cf_<n>_retired_YYMMDD`
(`app/Domain/CustomFields/FieldSchemaPlanner.php:16-19`,
`app/Infrastructure/Services/MySqlSchemaReconciler.php:87`). That regex is what
makes "the reconciler dropped `starts_at`" structurally impossible rather than
carefully avoided.

### The two status axes

This is the part of the direction that does not exist yet, and it is worth
understanding before anyone extends `appointment_statuses`, because getting it
wrong is a migration nobody wants to write twice.

A record is usually touched by **two teams with different definitions of
done**. An intake team books the appointment; a field team turns up. Their
outcomes are independent: a call that ends in a confirmed booking is a success
for intake and says nothing about whether anyone was home. A visit where the
customer refused to sign is a failure at the address and does not retract the
booking. **One pipeline cannot express a row that is a success on one axis and
a failure on the other**, and forcing it to produces a status list that grows
combinatorially and satisfies neither team.

So the design is two independent status columns with two owners, two permission
sets and two histories. Commission keys off one, recycling off the other, and
reporting needs both.

Today there is exactly **one** axis. There are zero `call_status` columns
anywhere in `app/` or `database/`, and `appointments` carries a single
`assigned_admin_id`
(`database/migrations/tenant/2026_08_29_000004_create_appointments_table.php:45`).
The second axis, the second owner, and the per-team restrictions that go with
them are **one coherent feature**. Building any of the three alone yields a
half-model that is worse than either end state — a second status column with
one owner is a column nobody can be held to, and a second owner with one status
is two names on one outcome.

---

## 2. Configurable languages

There are two lists of languages in this system and they answer different
questions. Confusing them is the most common way to destroy a tenant's data
here, so the distinction is enforced in code rather than left to care.

| | Bounded by | Because |
|---|---|---|
| What the interface **asks for** and **offers** | `locales.enabled` | Nobody should fill four authoring tabs to run a business in two. |
| What may be **stored** and what a write is **validated** against | `config('app.available_locales')` | A tenant that switches French off must not have its existing French labels rejected on the next save, or silently deleted. |
| What is **rendered** at read time | the `SetLocale` cascade, unchanged | person's `locale` → tenant default → `Accept-Language` → app default. |

`config('app.available_locales')` is what the **product** can render — the
directories under `lang/`, currently pt/en/es/fr. `locales.enabled` is what
this **organisation** chooses to publish in, always a subset. The one class
that answers both is `app/Application/Services/TenantLocales.php`:
`enabled()` (line 46) returns the tenant's list intersected with the platform's
and is never empty, `default()` (line 68) is guaranteed renderable,
`defaultAmongEnabled()` (line 84) is guaranteed offered, and `forAuthoring()`
(line 107) is the single payload every screen that authors translated content
receives — `{enabled, default, available}` together, so the three modules that
ask cannot drift on what "the tenant's languages" means. They had already
drifted once: the templates editor honoured the tenant's list while the custom
field dialog offered all four, which a tenant reads as a bug.

**The rule, and it has to hold before the first tenant switches a language off:
disabling a locale hides its tab; it never deletes a translation.** Re-enabling
brings the text back. That is the difference between a display preference and a
destructive operation.

Which is why **a write is validated against the wider list on purpose**.
`CreateCustomFieldRequest` bounds label locales by the platform list and says so
in a comment at
`app/Http/Requests/CustomField/CreateCustomFieldRequest.php:48`, while
`CustomFieldController::index()` sends `$locales->forAuthoring()` so the dialog
draws tabs for the enabled ones
(`app/Http/Controllers/Api/Admin/CustomFieldController.php:87`). A label
authored while French was on, edited after French was switched off, must still
save. **Any editor that replaces a whole label set rather than merging into it
will delete the hidden translations** — the update path is written to merge,
and to treat an explicitly emptied label as a deletion the person asked for
(`CustomFieldController.php:158`).

The pair itself is validated where it is written.
`locales.enabled` must be a non-empty array of renderable codes and
`locales.default` must be one of the **offered** ones, not merely a renderable
one, because a default outside the enabled set marks a tab that is never drawn
(`app/Http/Requests/Admin/UpdateSettingRequest.php:31-61`). The bulk endpoint
judges a batch as a whole: it reads the incoming `locales.enabled` and
validates `locales.default` against **that**, not against what is currently
stored, or enabling French and making it the default in one request would be
impossible (`app/Http/Controllers/Api/Admin/SettingController.php:108-125`).

Neither key is owned by `SettingSeeder` any more. Both sit in
`PLAN_OWNED_KEYS` (`database/seeders/SettingSeeder.php:18`) alongside the
`features.*` flags, so a backfill run cannot undo a tenant's choice.

---

## 3. State of play

Every row below was read from the source on 2026-09-07. Where the coordinator
folder's snapshot disagrees, this table is the one that was checked.

### Foundations

| Subsystem | State | Proof |
|---|---|---|
| Multitenancy, database-per-tenant | **built** | `app/Application/UseCases/Tenant/ProvisionTenantUseCase.php` |
| Roles and rights (RBAC) | **built** | `app/Application/UseCases/Admin/Authorization/CheckAdminPermissionUseCase.php:13` |
| Restrictions (negative verbs) | **absent** | no table, no class, no reference anywhere in `app/` |
| Data scope (allow-list per admin) | **absent** | see §4.2 |
| Immutable audit log | **built** | `routes/api.php:314-320`, read-only by design |
| Per-record status history | **built** | `app/Models/Appointment.php:27-76`, model event, label copied at write time |

### The entity and its list

| Subsystem | State | Proof |
|---|---|---|
| `appointments` as the one entity | **built** | `database/migrations/tenant/2026_08_29_000004_create_appointments_table.php` |
| Agenda (day/week/month, grouping, counts) | **built** | `app/Application/UseCases/Agenda/BuildAgendaUseCase.php` |
| Route optimisation, server-side | **built** | `routes/api.php:284`, gated on `features.route_optimization` |
| Polymorphic subject, resolved | **built** | `app/Application/Services/AppointmentSubjectResolver.php:137-148` — allow-list, one registered type (`user`) |
| Free-text search, column sorting | **absent** | `AgendaController::index()` validates six query parameters; none is a search term |
| A flat `GET /appointments` list | **absent** | only `/agenda` and `/appointments/{id}` exist (`routes/api.php:235-260`) |
| Saved filter presets | **absent** | no occurrence of "preset" in `app/` |
| Person and money on the row | **absent** | no `person_name`, `person_phone`, `amount` columns |
| Second status axis, second owner | **absent** | no `call_status` anywhere; one `assigned_admin_id` |

### The form engine

| Subsystem | State | Proof |
|---|---|---|
| Field definitions as data, real `cf_<n>` columns | **built** | `app/Domain/CustomFields/FieldSchemaPlanner.php`, `app/Infrastructure/Services/MySqlSchemaReconciler.php` |
| The type set | **built** — seven types | `app/Providers/CustomFieldServiceProvider.php` registers text, textarea, integer, decimal, date, checkbox, select |
| Edit a definition | **built** | `PATCH /api/admin/custom-fields/{id}` (`routes/api.php:279`), presentation only — type and `is_filterable` refused |
| Retire a definition | **partial** | `DELETE` sets `retiring` and the reconciler renames the column (`app/Application/UseCases/CustomField/UpdateFieldDefinitionUseCase.php:161-199`); **the column is never reclaimed** — see §4.5 |
| Per-role masking, deny-wins | **built** | `app/Application/CustomFields/FieldViewer.php`, `FieldViewerFactory.php:45` uses all assigned roles including inactive ones |
| Presentation slots | **partial** | three declared, one read — see §4.3 |
| Questionnaires | **absent** | — |

### Vocabulary, templates, documents

| Subsystem | State | Proof |
|---|---|---|
| Tenant owns its types and statuses | **built** | `app/Http/Controllers/Api/Admin/AgendaVocabularyController.php`, `routes/api.php:243-249` |
| Per-locale templates | **built** | `templates.locale` + `translation_group_id` |
| Template merge fields | **partial** — a stub | `app/Infrastructure/Services/StubMergeContext.php:17` returns five hardcoded keys |
| A status change sends a message | **absent** | templates exist; no trigger reads a transition |
| Agent documents, internal vs published | **built** | `routes/api.php:224-228` |
| Files on object storage, quota-enforced | **built** | `routes/api.php:287-289` |

### Data in and out

| Subsystem | State | Proof |
|---|---|---|
| Import wizard | **absent** | — |
| Export with field selection | **absent** | the only CSV writer in the product is `app/Http/Controllers/God/FinancialReportExportController.php`, operator-only |
| Lead intake API / webhooks | **absent** | — |
| Duplicate detection, capacity slots, recycling | **absent** | the scheduler exists to hang the third on |
| AI chat over tenant data, read-only | **built** | `app/Application/AgentTools/`, tool loop and one-turn grant |

---

## 4. The named gaps

These are the ones that sit across the value path rather than beside it. Each
is small to state and expensive to discover at the wrong moment.

### 4.1 A permission slug added to `PermissionSeeder` reaches no existing tenant

Permissions are rows in **each tenant's own database**. `PermissionSeeder` and
`RolePermissionSeeder` are invoked from exactly one place — inside
`ProvisionTenantUseCase::execute()`, at
`app/Application/UseCases/Tenant/ProvisionTenantUseCase.php:78-82`, after the
tenant's migrations have run. **There is no `tenant:seed` command, and nothing
else in `app/Console/Commands/` re-runs either seeder.** `tenant:migrate`
reaches every tenant database, but it runs migrations and nothing else.

So a slug added to `database/seeders/PermissionSeeder.php` today lands in every
tenant provisioned tomorrow and in **none** of the ones that already exist.
Those tenants keep a `permissions` table that is missing the row, their roles
never reference it, and every admin holding a narrowed role is refused a feature
that shipped.

**The gap is invisible in testing**, which is why it survived. A freshly
provisioned tenant's only admin is a super admin, and
`CheckAdminPermissionUseCase::execute()` returns true on `isSuperAdmin()` before
consulting any role at all
(`app/Application/UseCases/Admin/Authorization/CheckAdminPermissionUseCase.php:13`).
Every manual check passes. The failure appears the first time an ordinary admin
touches the feature, on a customer's installation.

**The pattern that works, and the one to copy, is a tenant migration** that
inserts the permission *and* grants it to the full-access roles the way
`RolePermissionSeeder` does. Three exist:

- `database/migrations/tenant/2026_09_04_000002_seed_custom_field_permissions.php`
- `database/migrations/tenant/2026_09_06_000003_seed_agent_document_permissions.php`
- `database/migrations/tenant/2026_09_07_000003_seed_appointment_manage_permission.php`

All three are idempotent, all three mirror `RolePermissionSeeder::FULL_ACCESS_ROLES`
(`super-admin`, `admin`) by hand, and the first is also present in
`PermissionSeeder` via `firstOrCreate` so the two writers can coexist — a plain
`create()` there would hit the unique slug index and kill provisioning for every
new tenant, public signup included.

**Two consequences worth stating plainly.** First, `PermissionSeeder` is no
longer the complete list of a tenant's permissions: `document-read`,
`document-manage` and `appointment-manage` exist only in migrations. A tenant
currently holds 39 slugs — 36 from the seeder and 3 from migrations — and
counting them from the seeder alone is wrong. Second, granting to
`super-admin` and `admin` is all any of these do; **a tenant that has narrowed
a role, or invented one, still has to grant the new slug by hand**, and nothing
tells them a new one appeared.

`AdminRolePermissionSeeder` is not the answer and must not be pressed into
service. It assigns roles to two admins found by hardcoded e-mail addresses
that exist in no provisioned tenant, and it calls `$this->command->info()`
unguarded, which is a fatal error when a seeder is invoked as
`(new Seeder)->run()` — the way provisioning invokes them.

### 4.2 Masking is per column; an ethical wall is per row

Per-**column** masking is real and carefully built. `ProjectCustomFieldsUseCase`
is the only thing that turns a stored custom value into something a client
sees, and **it takes a viewer as a required argument** so that a caller who
forgets to think about who is asking does not compile
(`app/Application/UseCases/CustomField/ProjectCustomFieldsUseCase.php:13-36`).
Every other path is closed by construction: `HasTenantFields` hides every
`cf_*` attribute by regex over the attributes actually present, not by asking
the catalogue, so it still holds on a tenant whose migrations have not run and
inside a Horizon worker whose catalogue failed to compile
(`app/Models/Concerns/HasTenantFields.php`). That second point is load-bearing
beyond serialisation: `HasAuditLog` strips `$hidden` before writing, and
`audit_logs` is immutable, so without the trait every masked custom value would
be copied into a table nobody can ever clean.

Per-**row** scope does not exist. `AgendaController::index()` authorises
`appointment-read` once and hands the whole window to `BuildAgendaUseCase`
(`app/Http/Controllers/Api/Admin/AgendaController.php:40`). The use case
applies `assigned_admin_id` only when the **caller supplies it as a filter**
(`app/Application/UseCases/Agenda/BuildAgendaUseCase.php:110`) — that is a user
choosing a view, not a permission being enforced. Hiding `cf_4` therefore
leaves the hearing's title, its lawyer, its time and its address fully visible
to anyone holding `appointment-read`.

Two things follow. **The row scope belongs in the projector**, next to the
column rules, because that is the one place every read already passes through;
applied anywhere else it will be bypassed by the next call site. And **every
new column added to a list must declare whether it participates in masking** —
a tenant-defined field holding a company name will happily leak exactly what
the dots are hiding, which is why the agent tool already nests custom values
under their own key rather than merging them into the row.

The same rule reaches forward to export: **an export must go through the
projector, or it bypasses masking and dumps raw columns.** There is no export
today, which is the cheapest moment to write that down.

### 4.3 Two of the three presentation slots have no reader

A host declares named places where a custom value may surface outside the form.
`AppointmentsHost` declares `card.badges` and `card.subtitle`
(`app/Domain/CustomFields/Hosts/AppointmentsHost.php:49-53`); `UsersHost`
declares `row.secondary` (`app/Domain/CustomFields/Hosts/UsersHost.php:53-57`).
All three are offered to the tenant by the configuration screen, because
`CustomFieldController::hostCatalogue()` ships `$host->slots()` verbatim.

Only `card.badges` is ever read — twice, both in `BuildAgendaUseCase`
(lines 76 and 272). `UserController::index()` sends the field **context** for
the list and no per-row values at all
(`app/Http/Controllers/Api/Admin/UserController.php:51`), so a field placed in
`row.secondary` is configured, occupies a real column and an index slot, and
renders nowhere.

This matters more than a missing feature usually would, because the design
principle behind slots is that **cells compete and columns do not**: a tenant
adding a field chooses which existing cell it joins, since a design that only
appends columns runs out of screen in a week. A slot that silently swallows the
choice teaches the opposite lesson.

### 4.4 There is no viewer for an end user

`FieldViewerFactory` has one method, `forAdmin(?Admin)`
(`app/Application/CustomFields/FieldViewerFactory.php:20`). Projection requires
a viewer, so **a custom field describing a patient can never be shown to that
patient**. The whole end-user side of tenant-defined fields is blocked on a
second viewer, a self-scoped read use case and an endpoint.

The shape it should take already exists next door.
`App\Application\AgentTools\User\SelfScopedTool` is the stance the user side
takes elsewhere: end users have no roles and no permissions, because
permissions describe who may administer the tenant and an end user administers
nothing, so a user-facing read is not *authorised* — it is built so it cannot
return anyone else's data, with identity taken only from the actor and never
from an argument
(`app/Application/AgentTools/User/SelfScopedTool.php`). A `forUser` viewer
should be a bypass-free viewer with no roles, and the scoping should live in
the query, not in the field rules.

Note also that `FieldViewerFactory` must stay resolved per request and never
registered as a container singleton: on a long-lived Horizon worker it would
carry tenant A's admin into tenant B's job.

### 4.5 `fields:purge` does not exist

Retiring a custom field sets `state = retiring`, and the reconciler renames the
column to `cf_<n>_retired_YYMMDD` and drops its index. It is never a
`DROP COLUMN`, deliberately — these columns hold tenant data, and "deleted by
accident" has to be answerable with an UPDATE rather than a restore.

Two docblocks then say the real drop is `fields:purge`, behind `--confirm` and
`--actor` (`app/Http/Controllers/Api/Admin/CustomFieldController.php:196` and
`app/Application/UseCases/CustomField/UpdateFieldDefinitionUseCase.php:159`).
**That command does not exist.** `app/Console/Commands/` contains
`fields:reconcile` and `fields:seed-demo`, and no `fields:purge`. Retired columns therefore
accumulate against the host's column and row-byte ceilings forever, and the
comments read as a description of something shipped. Either write the command
or change the comments; leaving it is how a ceiling gets hit by a tenant who
did nothing wrong.

Note that retiring a `pending` field is refused outright
(`UpdateFieldDefinitionUseCase.php:163-170`): its column was never created, so
there is nothing to rename, and retiring it would leave a row the planner
revisits forever looking for a column that does not exist. A `failed` one, by
contrast, is retirable on purpose, because a definition counts against
`limits.max_custom_fields` while it is pending, live *or* failed — so before
that a field whose reconcile failed was a permanent charge against a paid quota
with no interface anywhere that could release it.

### 4.6 Merge fields cannot reach the tenant's own vocabulary

`StubMergeContext` returns a fixed catalogue of five keys — `first_name`,
`last_name`, `email`, `zip`, `date` — with fake values
(`app/Infrastructure/Services/StubMergeContext.php:17-26`). Every renderer, the
field picker in the editor and the preview endpoint work against it. **No
custom-field placeholders exist**, so a tenant that has invented its own
vocabulary cannot get any of it into a letter or a PDF. The interface it
implements is the right seam — `MergeContextInterface` implemented once against
a real entity would leave the rest of the templates module untouched — but
nothing implements it yet.

### 4.7 Two feature flags nobody can set

`AppointmentsHost` and `UsersHost` gate on `features.custom_fields_appointments`
and `features.custom_fields_users`
(`app/Domain/CustomFields/Hosts/AppointmentsHost.php:46`,
`Hosts/UsersHost.php:50`). Neither key is written by `SettingSeeder`, by any
subscription plan, or by the GodAdmin plan form. They resolve only through the
`Settings::get($key, true)` default, read in two places —
`CustomFieldController::assertFeatureEnabled()`
(`app/Http/Controllers/Api/Admin/CustomFieldController.php:264`) and
`CustomFieldController::hostCatalogue()` (line 283), which is what reports each
host's `enabled` state to the configuration screen.

Absence meaning ON is the right default and is documented there — a tenant
provisioned before the feature existed has no such row, and defaulting it off
would take the feature from everyone who predates it. But the consequence is
that these two flags are **unsettable**: there is no operator surface that can
turn either off. Contrast `features.agenda` and `features.route_optimization`,
which `SettingSeeder` creates with explicit defaults
(`database/seeders/SettingSeeder.php:50-53`) and lists in `PLAN_OWNED_KEYS`.

### 4.8 Plan mirrors drift, and the repair is manual

A tenant's `features.*` and `limits.*` settings are a **mirror** of its
subscription plan, written at provisioning and again when the plan changes.
`ChangeTenantSubscriptionPlanUseCase` fires only when a tenant **moves** plan,
so editing the Pro plan's features reaches no existing Pro tenant until
somebody runs `tenant:sync-plan-settings`
(`app/Console/Commands/SyncTenantPlanSettings.php`). That command is read-only
by default; `--apply` writes, because a command whose default is to change every
tenant's feature flags is one somebody runs by accident exactly once. Its report
reads the database rather than the settings cache, since drift arriving from
outside the app is the kind worth finding.

This is worth knowing because it has already bitten. `SettingSeeder` used to
own the `features.*` values and wrote them with `updateOrCreate`, so re-running
it reset every tenant's mirror to the seeder's opinion: on 2026-09-06 three of
four tenants here had a setting contradicting their plan, including **two
paying tenants whose `features.ai_agent` was silently off**. A feature gate
reads `false` exactly as it reads a deliberate choice, and nothing anywhere said
so. The seeder no longer owns those keys
(`database/seeders/SettingSeeder.php:18-32`), but nothing runs the sync on a
schedule either.

---

## 5. Two questions that need an answer before they need an estimate

Neither is a task. Both change what gets built, and guessing at either produces
work that has to be undone.

**Is there a third noun?** Custom fields express attributes of a row. They
cannot express a relation — a property manager needs a building and a unit, and
owner-to-unit is many-to-many. Either hosts become cheap enough to add that a
vertical brings its own, or that vertical is out of scope, or a generic
child-entity mechanism gets designed. Adding a custom-field host is currently
one class implementing `CustomFieldHostInterface` plus a registration, which is
cheap; a *relation* is not, and no amount of `cf_<n>` columns will become one.

**Does the person become an entity?** `users` is a login and nothing more:
`id`, `name`, `email`, `password`, `email_verified_at`, `last_seen_at`,
`locale` (`database/migrations/tenant/0001_01_01_000000_create_users_table.php:16-22`
plus the 2026-08-25 locale migration). Every vertical needs a phone number, and
today the only answer is a text custom field on the `users` host. Either the
core grows a contact record — with the reserved-column discipline `UsersHost`
already documents, since `email` is the login identity and `locale` is the first
link of the `SetLocale` cascade — or "everything a person is, is a string" gets
accepted and written down. Right now it is neither, which means it is being
decided by default, one field at a time.
