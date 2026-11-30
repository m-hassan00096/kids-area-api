# Technical Plan — Employees Core (F01)

> Status: FS01–FS08 and TP01–TP10 discussion approved; written module/spec/plan and 40-task breakdown prepared for review on documentation PR #22. 0/40 tasks completed; 20 ACs Not Run. No Employees implementation. Explicit documentation merge and separate implementation authorization required. See [tasks](tasks.md).
> Baseline develop `a355c8dc1ca2ec82b3deb6a3d5d74abd0751ffc2`, verified People F02 PR #21 (CI 46267040288, 415 tests / 42,588 assertions, 13 migrations, 37 routes, 27 permission definitions, 11 Select providers). Documentation/spec head `3cd1dc1877184b0c92bff1cae1590b2a3475b49d`, CI 46316653365 succeeded. These are previous-version evidence, not Employees acceptance.
> Sources: [F01 spec](spec.md), [Employees](../../../docs/03-modules/employees.md), [Identity](../../../docs/03-modules/identity.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Architecture](../../../docs/01-architecture/backend-architecture.md), [Standards](../../../docs/02-standards/), [People F02 plan](../../people/children-guardians-management/plan.md), and actual locked source inventory. Laravel 12.73.0, Sanctum 4.5.0, nwidart 12.0.6, Spatie Permission 6.25.0, Query Builder 6.4.4, PHPUnit 11.5.58, Pint 1.30.4; PHP 8.2 supported target and MySQL 8 InnoDB. No dependency addition/update, new subsystem, scheduler, cache service or frontend implementation.

## 1. Decision register

| ID | Approved design; implementation evidence still required |
|---|---|
| TP01 | Two new tables; restrictive FK, unique job name, nullable unique employee phone/User/photo key, integer statuses and attendance type. Additional indexes only after measured need. |
| TP02 | nwidart Employees module, actual existing project conventions; thin controllers, FormRequests, explicit Resources, Actions, localized enums, small purpose-specific services. No Repository layer. |
| TP03 | Eight business mutation Actions, optional account created after employee save; no independent status, account-read, photo API or account-delete action. |
| TP04 | Single outer InnoDB transaction and existing Identity mutex; consistent lock order, current staff authorization/session, named constraints; 5s wait, one attempt, no uncertain commit replay. |
| TP05 | Identity-owned reusable account mutation internals; atomic link/name projection/disable and native credential revocation. Founder-self routes only; retire three old Users routes. |
| TP06 | Add 10 permissions/4 providers; reviewed additive Manager-only provisioning; preserve existing grants and establish nine-essential viability at cutover. |
| TP07 | Direct public employee-photo URL only; existing neutral ImageNormalizer, unique generated names, bounded files, safe staged/reference-aware lifecycle. Other photos/files private. |
| TP08 | Spatie Query Builder, literal grouped search, 15/100 pagination, projected eager loads and measured EXPLAIN; no speculative cache or index. |
| TP09 | Guarded real MySQL/native HTTP/schema/forward/security/races/fault/files/performance/regression tests; 200/500/2000/10000 synthetic employee scales. |
| TP10 | Incremental ordered tasks, exact-head CI and final review, explicit merge to develop only. |

## 2. TP01 — Schema and forward migration

Candidate exact migration paths, following current latest 000013 and single-table DDL conventions:
- Modules/Employees/database/migrations/2026_11_30_000014_create_jobs_table.php
- Modules/Employees/database/migrations/2026_11_30_000015_create_employees_table.php

Candidate DDL (must first pass isolated real MySQL preflight; actual source may use equivalent explicit schema builder if verified identical):

```sql
CREATE TABLE jobs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(255) NOT NULL,
  is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_jobs_name (name),
  CONSTRAINT chk_jobs_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
  CONSTRAINT chk_jobs_status CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE employees (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL DEFAULT NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  address VARCHAR(500) NULL DEFAULT NULL,
  photo_path VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  attendance_type TINYINT UNSIGNED NOT NULL,
  notes TEXT NULL,
  is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  KEY ix_employees_job_id (job_id),
  UNIQUE KEY uq_employees_user_id (user_id),
  UNIQUE KEY uq_employees_phone (phone),
  UNIQUE KEY uq_employees_photo_path (photo_path),
  CONSTRAINT fk_employees_job FOREIGN KEY (job_id)
    REFERENCES jobs (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_employees_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_employees_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
  CONSTRAINT chk_employees_phone CHECK (
    phone IS NULL OR (CHAR_LENGTH(phone) = 11 AND phone NOT REGEXP '[^0-9]')
  ),
  CONSTRAINT chk_employees_attendance_type CHECK (attendance_type IN (1,2)),
  CONSTRAINT chk_employees_status CHECK (is_active IN (0,1)),
  CONSTRAINT chk_employees_notes CHECK (notes IS NULL OR CHAR_LENGTH(notes) <= 2000)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Verify actual MySQL support for all proposed CHECK expressions (including REGEXP); if engine rejects a candidate expression, report and use reviewed equivalent, never silently omit required phone integrity. Strict UTC, InnoDB, MySQL >=8.0.16; verify actual users.id type/FK compatibility before migration. No cross-table CHECK for active job/account or founder link (MySQL does not support cross-table CHECK; enforce within owning Actions/current lock; test direct unauthorized API input and RESTRICT FK). Exact DDL and FK CHECK restrictions must be measured, not assumed. No users-table destructive migration, schema placeholders or grant writes in migrations. Named unique phone/name errors -> field-specific 422; key collision of generated photo or impossible duplicate User link is internal or proven state conflict, never blanket duplicate mapping. Both nullable unique keys and multiple null values tested. No separate status/attendance indexes unless measured need. Job name equality uses verified utf8mb4_unicode_ci behavior including case/accent/Arabic diacritics/historical exact comparisons; verify real unique/equality/LIKE matrix, do not add language folding or change collation without approval if semantics conflict. Name duplicate among employees permitted.

One CREATE per forward migration; MySQL DDL implicit commit acknowledged, verify populated forward migration from exact 13-migration baseline, existing roles/grants/markers/sessions/private photo bytes and domain rows unchanged, two empty tables and two ledger rows; simulate first CREATE completed and resume safely, repeat migrate no-op. No destructive down on populated production; follow existing forward-only reviewed recovery (restore or separately reviewed preservation). No live migrations. Real FK/ownership protections for future contracts/attendance/finance belong to their actual owner features.

## 3. TP02–TP03 — Module structure, actions and inputs

Use existing module discovery/status and namespaces (inspect actual module.json/composer/provider conventions before adding); Models Job, Employee; three integer-backed enums JobStatus, EmployeeStatus, AttendanceType with Eloquent casts and Arabic translations. Relations Job hasMany employees, Employee belongsTo job and nullable canonical Identity User. No additional User model or bidirectional duplicate FK. Module service provider registers four Select providers; exact route registration consistent with People and route caching.

Eight Actions: CreateJobAction, UpdateJobAction, DeleteJobAction, CreateEmployeeAction, UpdateEmployeeAction, DeleteEmployeeAction, CreateEmployeeAccountAction, UpdateEmployeeAccountAction. Thin JobsController/EmployeesController (separate EmployeeAccountController if helpful to keep concerns clear), specific list/detail Resources when distinct, FormRequests for validated fields and list queries. Small EmployeeMutation, constraint mapping and photo lifecycle/storage services based on existing Family patterns; reuse Identity services instead of generic framework. Use correct module app/ paths, lang/ar, routes/api.php, migrations; tests in current shared guarded tests harness. No new autoload dependency or repository/service boilerplate.

Exact 12 API routes and fields in spec §4. Jobs create {name}, update {name,isActive}. Employee create name,jobId,attendanceType, optional phone/address/notes/photo; update requires ordinary fields and isActive; optional ordinary fields clear; photo omission/null retains, removePhoto true clears, new file replaces; conflict invalid. Employee POST returns id only, all other writes data []. Strict positive IDs, exact integer 0/1 and 1/2 public enum types; multipart normalize exact decimal strings/booleans without accepting arbitrary coercion. Reject unknown fields/query keys and disallowed account payload, invalid UTF-8/arrays, client storage key/URL and arbitrary userId. Reuse existing FormRequest/error patterns. Account JSON uses exact Identity credential rules; no trim of passwords/username, no password/photo in other inputs. Founder retained original form contract unchanged except target scope.

PHP 8.2 native multipart PUT limitation: reuse exact FirstPartyCors native POST multipart scalar _method=PUT transport ONLY on canonical /api/v1/employees/{positiveId} for ordinary general update; no extra alias route, header/query/JSON override, account/status/delete override, broader method spoofing. Preserve existing Users founder and People multipart behaviors. Extend normalization/CSRF/sensitive paths in bootstrap/app.php and existing middleware by precise scope; validate parsed fields/files, native UPLOAD_ERR_* and mixed collisions, document native PHP collapse of raw duplicate parts (no custom parser). Apply authorization before record lookup; unknown or malformed requests use existing safe Arabic response mapping. No separate photo GET, photo query representation or account GET.

## 4. TP04 — Transaction, locks and failure semantics

Source inspected: IdentityMutex rejects outer nesting; CurrentStaffMutation::lockPrepared rechecks original staff request, locks effective role/user/pivot authority and initiating session, reports lost session distinctly; IdentityAccessMutation owns outer transaction and postcondition; CredentialRevocation requires caller-owned transaction and revokes auth generation/session rows. FamilyMutation uses same mutex/current staff binding, 5s session lock timeout, one transaction attempt and outcome tracking. Do not invoke existing CreateUserAction/UpdateUserAction as an independent nested transaction.

Proposed exact lock/order refinement for implementation review: permanent manager Role row -> current role/user/pivot/permission access rows in existing stable order and affected existing User rows -> initiating session via CurrentStaffMutation -> relevant Job rows ascending ID -> Employee row(s) ascending ID -> DML/new account link, target session revocation using already locked User -> postcondition in same mutex/transaction. Discover affected IDs under manager mutex using authoritative primary/current reads; existing linked User lock before domain locks, never trust pre-admission snapshot; recheck FK/link/job state under domain row locks. No new access-row acquisition with reversed ordering after session locks: if currentHasAll repeats already locked rows, verify no new lock-order path (new User/role membership created under mutex); adapt existing prepare boundary for combined permissions and necessary target rows before session locking. Identity/Login/Profile/Role changes share the same established access lock order, and all cooperating Employee writers must hold same manager mutex. Prove with real overlapping connections; refine ordering if needed before accepting affected tasks. Never use lock solely on UI-preloaded object.

- Job update/deactivate/delete serializes with employee assignment/create/update; lock job, check existence of any referencing employee (including inactive) on indexed job_id; reject 409 before state/name change if stop invalid; actual restrictive FK prevents delete race. Name unique collision safe.
- Employee create locks active job; update locks old/new jobs then employee, reads authoritative link and current status. Ordinary name/phone/etc changes never change userId/role. Rename triggers atomic narrow Identity projection. If disabling active linked account, require both fresh employee update and identity.users.update; no unprivileged state cascade; no session changes until authorized and locked.
- Account create/update requires employees.employees.show and corresponding Identity create/update; ensure actual Employee active on create or account enable, exact linked target, forbid founder link. Creation locks no-account state, creates User, one role via syncRoles, links Employee; either both committed or neither. Already linked -> 409, no orphan. Update with no account -> scoped 404. Account disable permitted with inactive employee, keep account inactive. Credential changes and disable coalesced to one generation increment when both apply. Same transaction preserves last viable admin.
- Employee delete locks job/employee and current link; reject linked account or real important references; restrictive FKs and named known dependency mapping. Unused delete cleans only owned photo after commit. No implicit account removal. Future owner references not invented.
- Current read/permission checks at execution even after earlier FormRequest validation; extend CurrentStaffMutation minimally to accept required set while preserving exact original auth/session ordering and error semantics. Conditional extra permission evaluated against authoritative linked active state, not submitted flag alone. Identity-owned constrained helpers use locked canonical models and no transaction/commit of their own. Shared nine/six postcondition depends on approved marker/cutover (see §6); no role bypass. Identity sensitive mutations preserve native logout/current-session cleanup after known self revocation; invalid stale session retirement only after known rollback as existing.

Use one attempt and bounded 5-second InnoDB wait, restore session variable in finally, same connection identity verification; preserve known committed, known rolled_back, unknown outcome states. No blind retries after ambiguous acknowledgement; safe 503 for established temporary DB/lock/connection failure, 500 unexpected; log only safe class/request ID/outcome, not raw exception payload or SQL/bindings. Photo cleanup/cache/native-session persistence failure after acknowledged commit must not report false rollback. Verify data state before repeating request after unknown result. Existing standard ordinary CRUD does not demand Idempotency-Key; account state/unique constraints protect duplicate create, no new idempotency store. Cache invalidation after commit/rollback as Identity requires, never clear unrelated data. No long image processing/network during locks; validate/normalize/hash and stage before transaction, recheck at commit. Explicit known failure injection tests.

## 5. TP05 — Reuse Identity without duplicated credentials

Extract only transaction-free, Identity-owned reusable credential/account create and update operations from actual Actions where appropriate; existing founder update/Avatar wrapper remains. Reuse UserRoleAssignment and native syncRoles, IdentityAccessMutation postcondition, CredentialRevocation, StaffSession, sensitive query redaction, username/email/password rules. Account initial password Argon2id, optional reset preserves exact hash on omitted/empty; self reset prohibited, Profile flow unchanged. New linked User has required name from employee, null phone/avatar, no duplicate personal data. Narrow name sync may be called by employee-update only, never accepts other User fields; enforce same linked non-founder target and no credentials/role/state mutation; no public general-purpose helper bypass. Protect founder ID1, last viable admin and active Role requirements even with stale sessions/races. No actor privilege escalation through submitted nested account fields.

Retire GET /users, POST /users, DELETE /users/{user}; keep GET/PUT /users/{user} and GET /users/{user}/avatar founder actor+target ID1 only, existing capability/validation/private avatar semantics. Deny non-founder/other target with existing permission-aware errors (403 feature denied, 404 concealed scope); retired path no longer registered (ordinary framework 404/405 as applicable, test actual routing). Preserve roles/auth/profile/Me/Selects, including userFilterRoles and inactive identity.users.delete definition. Do not change /auth/me schema, Role logic or password policy. Legacy account admin tests historically verified; update targeted route expectations and exercise equivalent protections through real linked employee routes; keep original baseline evidence through guarded historical schema/code fixture where needed, never remove meaningful security coverage simply to make CI green.

Existing unlinked non-founder accounts are explicit cutover blocker, not auto-mapped. Inventory only in guarded synthetic/isolated release preflight at this stage. No actual data, production shell or deployment. Fresh install bootstrap still creates only founder, after catalogue provision, existing ID sequence/empty-table protection. No founder employee record needed.

## 6. TP06 — Permissions, Selects and safe activation

Use EmployeesPermissions catalogue (five jobs.* and five employees.* keys from spec; Arabic aliases); aggregate into PermissionCatalogue and existing role-grant selection. Add candidate marker `employees.core.v1` in existing identity_feature_provisions (no table); review candidate CLI `identity:provision-employees-catalogue --confirm-reviewed-upgrade` following ProvisionFamilyCatalogueAction. Initial Manager-only ten grants (zero Reception); fresh seed full catalogue, existing seeded roles immutable and prior three marker prerequisites. Routine reseed adds missing definitions only, never regrants revoked defaults or resets aliases, roles, users or password. Preserve all existing grants on both defaults/custom roles; use native Spatie, atomic marker and cache clear with current manager mutex. Update BootstrapManagerAction to require marker and full fresh prerequisites, no silent seeder call or auto repair.

Important cutover design (concrete technical recommendation for written-plan review): preserve six baseline essential permissions before new marker; after successful marker, always enforce all nine. Reuse one Identity-owned applicable-essential resolver in current mutation/postcondition checks; do not use optional feature flag or role name bypass. Under the same mutex/transaction, before inserting marker, check exact migration ledger/new tables, prior markers/catalogue/guards and absence of non-founder standalone accounts or linked founder; verify valid pre-existing admin and nine-set viability AFTER adding only the ten new Manager grants. Existing custom-role-only viable admin may make default Manager grants insufficient: fail and roll back marker/new grants, require separately reviewed explicit grant correction, never auto restore unrelated permissions. Fresh catalogue path with empty users validates all required Manager grants as bootstrap prerequisites rather than demanding an existing User. Nonfresh path with missing founder/invalid empty baseline fails closed; no accidental ID1 creation. Repeated provisioning with existing marker must not restore defaults; verify state, no-op if valid; corruption/inconsistent marker fails safely. Explicit provision transaction is one attempt; lost commit verify marker/grants authoritative before retry. Definitions added independently by routine seed remain harmless without activation. Test both empty fresh and populated historical baseline, role/grant cache before/after rollback, competing calls, activation race and fault rollback.

Deployment is a separate approval/release gate: quiesce/maintenance (no mixed old/new writers) and backup; migrate, additive definitions, reviewed provision and verify marker/nine-capability usable path + frontend readiness before exposing new account routes or retiring old paths. New Employees/access-management writes must fail closed if prerequisites/marker missing; no compatibility route switch exposed to staff, no fallback to six after completed activation. Before marker, administrative preparation uses controlled existing-version/corrected deployment process only, not unreviewed live mutation. Preserve previous usable state on failed preflight/provision; rollback application routing under separately reviewed release procedure, never remove data or marker to bypass checks. No production execution in this work. Test route/bootstrap behavior on actual fresh/pre-activation/post-activation fixtures; do not assert historical six tests are valid for new nine without updating expectations and preserving historical proof.

Four providers through existing Core SelectRegistry: jobs active only id/name order name ASC,id ASC; attendanceTypes,employeeStatuses,jobStatuses static localized enum integer value/label. Exact spec permission OR allowlists; existing roles/userFilterRoles/permissions and 11 prior providers unchanged. Enforce one-to-five distinct registered keys, authorize all before any provider query, complete eligible options/no cap/no search/pagination; exact data array. No new trainer/account selector. Test static/read provider empty/nonempty, cross-module denied mixes and full batches. Use narrow SensitiveQueryScope for data reads as needed; no query binding logs.

## 7. TP07 — Employee public photos

Use existing Laravel Filesystem public disk, fixed `employees/` subtree, direct `/storage/employees/<opaque-key>.<ext>` URL resolved from trusted APP_URL/disk configuration, not Request Host, not client-supplied path. Use existing public storage link only if confirmed it maps exclusively to app/public (never app/private); do not link a private root. No API image route, no signed-url layer or generic media service. Exact host static serving, no directory listing/script execution, Content-Type/nosniff and public disk permissions require isolated verification. Non-sensitive employee profile photo only public by approved exception; User avatars and child images remain private. Anyone possessing URL can view, cached copies cannot be recalled.

Reuse neutral ImageNormalizer/ImageFormat/NormalizedImage (actual existing bounded GIF rejection/static JPEG/PNG/WebP, <=2MiB input <=2048 axes, canonical reencode <=512 axes/no upscale/metadata). Generated 128-bit random opaque key; enforce existing valid-key/extension/bytes checks, no symlink traversal, regular file and scoped root, no names/phone/IDs. Module-specific lifecycle with no duplicate decoder. Stage and verify complete canonical file before opening transaction, use exclusive write/no-overwrite and safe publication in served namespace; candidate bytes must be fully written before returning link, prefer private temporary sibling on same filesystem and exclusive publish where host supports (feasibility test); no incomplete referenced file. Verify trusted directory mapping and readable static permissions, no unsafe fallback if host cannot serve. Use nullable unique photo_path as generated key only. Capture old reference under lock; known commit remove only superseded owned unreferenced key, known rollback candidate only, unknown retain both. Check reference ownership and path regularity before delete; no deleting another employee's file. Failure before commit rolls back mutation; cleanup failure after known commit logs safe warning, retains orphan for controlled operator cleanup, no background cleanup or false rollback. Safe file and DB consistency tests (fault before/after write/close, collisions, corrupt file, stale key, ambiguous commit, racing replacement/delete, restore bytes). Preserve existing private disk/lifecycle tests. Include public-photo files alongside DB/private files in daily backup and isolated restore/release validation; no actual hosting change.

## 8. TP08 — Queries, performance and resources

Spatie Query Builder version 6.4.4, same validated custom filter/sort approach as People. Lists exact spec fields. Jobs list count + rows, search name, status filter. Employees list count + rows + projected job eager load (target 3 domain reads), never account/role/password queries for list. Detail job and optional authorized account + role projection, bounded reads (target 2 without account view; <=4 with account view; actual anomaly-safe role query may justify measured count); no relationship hydration of secrets or arbitrary nested fields. Use primary consistent read-only repeatable-read list snapshot matching People, bounded transaction, no write mutex for ordinary reads; detail snapshot when multiple queries. Ensure safe exact account projection and role anomalies (no arbitrary pick) from narrow Identity read code, no unprivileged account existence leak. No unapproved fields/includes/sorts. Job filters by retained ID, status exact; search max100 valid UTF-8 after trim; grouped literal name OR phone (only ASCII phone candidate where suitable) bound LIKE with ESCAPE '!', escape %, _, !; no arbitrary SQL. Default id DESC, id/-id/name/-name only, name sort stable id ASC tie. Page positive, default 15, clamp valid perPage>100 before query. No new pagination fields; empty list []. Select full options measure no truncation. Protect private JSON fields with no-store as existing sensitive patterns (public images exception). Avoid caching lists/options in V1. Verify EXPLAIN PK, FK, unique lookups, count/page, active jobs and search scan; only add index if clear evidence and within approved scope (else review change). Do not claim substring search can use B-tree prefix index. No production SLA.

## 9. TP09 — Error handling, privacy and testing

Use existing ApiResponse/HttpStatusCodeEnum, ApiErrors and Arabic module localization, safe field errors (name/phone/username/email/etc) and optional errors.code for known business conflicts. Named relevant unique/FK/state mapping, 422 validation / 409 valid-state conflict, 403 capability/404 scope, 401/419 existing session/CSRF, 400 malformed, 500/503 only appropriate. Preserve X-Request-ID. No raw submitted data, credentials/password hash, raw bindings, photo bytes/keys/internal paths, staff phone/address/notes, session IDs/token/headers or SQL in logs/query listeners/exception strings. Extend ProtectSensitiveQueries, sensitive request trim/exclusion/dontFlash and path-specific native HTTP admission, use SensitiveQueryScope for credential mutations/reads, restore previous logging/event state finally. Existing auth/session security unchanged; Audit deferred no audit evidence claimed. Safe outcome diagnostics only.

Use actual CI guarded MySQL 8.0 (PHP8.2, ext-gd/fileinfo, strict UTC), verify environment and exact isolated test DB name/connection/socket/port before any reset; never connect to production or local unknown DB. Reuse native HTTP/parallel connection/fault harness and existing historical fixture tests. Candidate employees preflight script uses actual candidate DDL and constraint matrix BEFORE registering new migrations; verify no fixture leaks, report real collation/EXPLAIN. Preserve tests for all prior features with explicit historical vs current scope inventories. Only expected new totals and superseded ordinary Users route/permission contracts change. Baseline historical migration files and lockfile unchanged.

| Coverage group (candidate test names) | Evidence requirements |
|---|---|
| EmployeeSchema / EmployeeForwardMigration | Real DDL, constraint direct negatives, collation, enum/default, two forward additions, populated baseline preserved, resume/repeat |
| EmployeeProvisioning / cutover | Marker/order/grants/rollback/race/cache, old six and new nine, custom admin, founder bootstrap, unresolved unlinked accounts block |
| EmployeeInput / Transport / MutationBoundary | Strict requests, native multipart, current permissions/session and outcome/fault mapper; no query/log leakage |
| EmployeeActions / EmployeePhotoInfrastructure | Actual eight actions, links/projection/revocation atomicity, file lifecycle/public serving boundary and restore fixture |
| EmployeeReadHttp / WriteHttp / AccountHttp | Exact list/detail/resources/search, public URL/null, credential/role/reset/status, no old route bypass |
| EmployeeAuthorizationHttp / SelectHttp / Privacy | Every capability independent, account omission, founder protections, all four options, mixed denies, auth/CSRF/privacy |
| EmployeeRaceHttp / FaultHttp | True overlapping MySQL connections: job assign vs disable/delete, duplicate phone/name/account, employee disable vs create/enable, delete vs create, linked rename vs account edit, role/permission change vs write, last viable admin, lock timeout, rollback/uncertain commit, self-session safety |
| EmployeePerformance | 200/500/2000/10000 synthetic employees, no expectation of actual site size; representative job mix and linked accounts; list/filter/search/detail/select/read counts, query plan, writes/lock time, memory/bytes and image normalization/serving; measured costs and bottlenecks |
| Full CI | Existing Foundation/Activity/Customer/Family jobs plus proposed focused employee-preflight job; nonzero discovered tests, composer validate/check-platform/audit locked, full PHPUnit, Pint, module/scope and route cache |

At each synthetic scale record exact dataset, actual MySQL/PHP, EXPLAIN, repeated measured medians/range, query/domain counts, memory, payload, write/lock times and contention. Avoid speculative performance thresholds or fabricated numbers; select options uncapped, scan/search and global mutex known growth watchpoints. Target after implementation 15 migrations, 46 registered API route definitions, 37 permissions, 15 Select providers, nine essentials post activation (verify actual counts before/after route cache). Five CI jobs proposed, preserve prior four. All AC01–AC20 Not Run until actual evidence. Hosting static serving/backup, data migration approval and production SLA are separately gated.

## 10. TP10 — Delivery and review

Ordered phases for tasks.md review:
A. Source/baseline, cutover and real candidate schema/public file feasibility.
B. Module, two migrations, models/enums/localization and populated forward verification.
C. Catalogue/provision/activation/essential rule/bootstrap with isolated rollback and previous-version regression.
D. Transport, FormRequests, mutation boundary, constraint mapping; safe Identity shared internals and target scope.
E. Jobs/Employees general Actions, public photo lifecycle and conditional delete.
F. Account create/update and synchronized rename/status/session revocation; founder-only legacy target routes, resources and selectors.
G. Native integration, permissions, true races/faults/rollback/privacy and public serving/backup fixture.
H. Performance, exact-head full CI, evidence review, explicit implementation PR merge.

Tasks file must enumerate dependency-ordered items and map every AC01–AC20 to test evidence; no checked task from design alone. Before implementation: user reviews written plan and tasks, explicit documentation PR #22 merge, verify develop and create separate feature/employees-core branch. No merge of implementation without exact-head green CI, review of changes and explicit approval. Update single handoff at major milestones; record actual commit/tree/run/job IDs. Keep F02 contracts and later modules deferred. Do not run production data, credentials, grants, migrations, deployment or backups from implementation work.

## 11. Written-plan review defaults and remaining gates

TP01–TP10 are approved discussion decisions. The exact candidate migration names/DDL, resolver/marker activation design, narrowed transaction lock order, static publication feasibility, query-count targets, focused fifth CI job and test names are concrete technical defaults chosen to implement that design with existing conventions. They require written-plan review and guarded feasibility/testing; do not claim these were separately field-by-field approved or implemented. If real DDL, host serving, activation or lock-order evidence contradicts the plan, stop affected implementation and review the smallest necessary change. Existing non-founder unlinked accounts remain a release blocker if found; no production inventory done. User approved public employee photo URL exception only. No broader public file access.
