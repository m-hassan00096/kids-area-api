# Activities F04 — Class Exceptions & Schedule Adjustments | Technical Plan

> **Status:** User explicitly approved this technical design and TP-R01–R08 on 2026-12-09 (Africa/Cairo) after approved functional spec D01–D10/R01–R07; requested detailed ordered tasks and AC traceability only. [tasks.md](tasks.md) submitted for review: 0/52 verified; all 19 F04 ACs Not Run. Design approval is not implementation, destructive fixture reset, executed DDL, performance proof or deployment approval. Preserve approved design below; historical proposal wording denotes the reviewed design, not unapproved scope.
> **Baseline:** develop 30eb889a6f731897028e95168b39a302df280e8c, F03 verified merged PR #31 and documentation PR #32; [CI #335](https://github.com/m-hassan00096/kids-area-api/actions/runs/48280746833) and [CI #336](https://github.com/m-hassan00096/kids-area-api/actions/runs/48299205055) 8/8. #336: 845 tests/150,649 assertions, Pint 544, native zero crashes. Current 21 migrations/61 routes/52 definitions/20 Select keys/nine essentials. F03 read/write measured at 5k/25k/100k classes; max managed read/write 48/36 MiB, separate RSS up to 136.45 MiB in #335. Prior-feature observations only. #337 started on previous spec-only head, not evidence for this plan or F04.
> **Sources:** approved spec, [Activities](../../../docs/03-modules/activities.md), [Employees](../../../docs/03-modules/employees.md), [F02 plan](../groups-weekly-schedules/plan.md), [F03 plan](../class-calendar-rolling-synchronization/plan.md), [F03 tasks](../class-calendar-rolling-synchronization/tasks.md), [architecture](../../../docs/01-architecture/backend-architecture.md), [API](../../../docs/02-standards/api-standards.md), [DB](../../../docs/02-standards/database-standards.md), [Code](../../../docs/02-standards/code-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Localization](../../../docs/02-standards/localization-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md). Inspected actual baseline migrations 20/21, ActivityMutation, ClassMutationContext, GroupMutationContext, ClassGenerationService, Update/DeleteActivityGroupAction, ScheduleConflictService, TrainerAssignmentGuard, TrainerEligibility, ActivityClassesQuery/Resource, ActivityClassInput, Identity activation/provision/seed, DeleteUserAction/DeleteEmployeeAction, PermissionCatalogue and IdentityScopeTest.

## TP01 — Architecture and affected code

Retain Laravel 12 modular monolith, MySQL 8/InnoDB, one location, Arabic-first, native Sanctum cookie/session and CSRF. Activities owns all four class operations, actual facts, history and narrowly scoped command receipts. Employees owns eligibility and contract facts; Identity owns current authority, activation, definitions and grants. No new runtime package, queue, job, Redis, scheduler, distributed lock, workflow engine, generic audit or generic idempotency platform. No Workforce/Payroll/subscription/attendance/makeup/POS/Finance placeholder or write. No new read/history endpoint or Select. Preserve F02 and F03 except explicitly approved revision extension, actual history protection and cancellation-aware actual assignment guard.

| Area | Proposed implementation |
|---|---|
| Activities routes/api.php | Four POST commands only; existing F03 routes unchanged |
| Http/Controllers/ActivityClassExceptionsController | Four thin methods, explicit Action delegation and shared ApiResponse |
| Http/Requests | StoreExceptionalActivityClassRequest, RescheduleActivityClassRequest, SubstituteActivityClassTrainersRequest, CancelActivityClassRequest; reuse strict raw JSON machinery of ActivityClassInput without broad changes |
| Http/Middleware | RequireActivityClassExceptionsCapability; independent capability, scalar ID, readiness after authority, no DB model binding |
| Actions | CreateExceptionalActivityClassAction, RescheduleActivityClassAction, SubstituteActivityClassTrainersAction, CancelActivityClassAction |
| Services | Focused ClassExceptionMutationContext, ClassExceptionConflictService or scoped existing service method, ClassChangeHistory, ClassCommandReceipt; reuse ActivityMutation, GroupCalendar, TrainerEligibility |
| Existing F02 | ClassGenerationService load/plan/persist/verify; Update/DeleteActivityGroupAction, retained schedule refs, revision increments incl trainer-only changes |
| Existing F03 | ActivityClassesQuery/Resource, expected hydration and tests. Missing-only insert/replay never mutate existing history/revision |
| Owner guards | TrainerAssignmentGuard, DeleteEmployeeAction/precise constraint mapping, Identity DeleteUserAction existing protected FK mapping |
| Identity | Separate exception definitions/stage sets, activation/grants/provision action/CLI, seeder and scope checks; no widened earlier stage sets |

Names can refine without changing the approved boundary. No repositories or extra framework.

## TP02 — Exact transport and responses

All paths relative to /api/v1; POST real method only, no override or query string. Current auth/session/capability before readiness and domain lookup. Route {class} canonical positive decimal within PHP_INT_MAX, invalid/unrepresentable target 404, no implicit DB model binding. Native JSON object, application/json (optional valid charset), max 8,192 raw bytes, depth 8, reject duplicate decoded keys (incl escaped aliases), unknown fields, arrays/scalars as object, form/multipart, numeric strings/fractions/exponents/bools for integer fields and raw/normalized input disagreement. Reuse F03 canonical validators. No global middleware change.

| POST path | Exact JSON fields | Capability | Success |
|---|---|---|---|
| /activity-classes/exceptional | groupId, date, startTime, endTime, trainerIds, reason | activities.classes.store_exceptional | 201, data.id |
| /activity-classes/{class}/reschedule | date, startTime, endTime, expectedRevision, reason | activities.classes.reschedule | 200, data: [] |
| /activity-classes/{class}/substitute | trainerIds, expectedRevision, reason | activities.classes.substitute | 200, data: [] |
| /activity-classes/{class}/cancel | expectedRevision, reason, isCompensable (conditional) | activities.classes.cancel | 200, data: [] |

All four require exactly one Idempotency-Key header: canonical lowercase UUID v4, 36 ASCII chars, variant [89ab], no commas/whitespace/multiple values; missing/malformed or observable merged duplicate 422 (idempotencyKey). Test actual native PHP repeated-header handling; if server collapses duplicates before Laravel, document the boundary and reject observable ambiguity rather than claim unobservable enforcement. Header is not authentication. Positive native JSON integer IDs <= PHP_INT_MAX; trainerIds list 1–10 distinct IDs, sorted for comparison/fingerprint. expectedRevision 1..9007199254740991, native JSON integer. Existing supported date grammar YYYY-MM-DD and HH:mm, same day, positive duration. Reason valid UTF-8, trim Unicode leading/trailing whitespace consistently once, 1–500 code points, preserve internal spacing/Arabic/English, proposed single-line with C0/C1 controls rejected. No casefold or Unicode composition changes. isCompensable must be JSON boolean: ordinary required; exceptional omit/false canonical false, true invalid; only cancel accepts it. Conditional kind validated from current authorized target or committed receipt on replay. Submitted nonexistent Employee IDs 422 trainerIds, missing group/class 404, conflicting state 409. No unauthorized probing.

Example exceptional response: {"success":true,"message":"تم إضافة الحصة الاستثنائية بنجاح","data":{"id":150}}. Others 200 data []. Same-key committed replay same semantic status (201 create) and minimal data/operation message, independent X-Request-ID. No replay metadata or full details via write capability. Client refreshes authorized detail/list. No new filters/sorts/includes.

## TP03 — Proposed additive schema, exact invariants and migrations

Four forward migrations in Activities, final inventory **25 migrations / 65 routes / 56 definitions / 20 Select keys / nine essentials**. Existing migrations 1–21 and class enum/identity/old keys retained. Names below proposed ordering. InnoDB, BIGINT UNSIGNED owner keys, utf8mb4_unicode_ci text, binary exact technical fields, strict MySQL >=8.0.16/UTC preflight. One CREATE/ALTER per migration; no grants, cleanup or destructive down. CHECK null handling must not rely on SQL UNKNOWN. No generic new table, no mutable compensation copy or separate manual flag; indexed history existence protects actual history.

### 22 — add_activity_class_revision (ALTER activity_classes)

revision BIGINT UNSIGNED NOT NULL DEFAULT 1 appended after existing columns; chk_ac_revision CHECK revision BETWEEN 1 AND 9007199254740991. Existing rows default1 after additive ALTER, no fabricated history/cancellation/actor; no backfill DML or editing migration 20. New ordinary/exceptional rows start1. Every actual mutation of time, status, schedule provenance or trainer set increments once (including F02 trainer-only and ABA in same second), none on unchanged/replay/no-op/read. Guard expected revision and verify affected count; no wrap/reset. No revision index needed (PK target). Future owners must increment on actual changes too.

### 23 — create_activity_class_changes_table

Immutable one header per actual F04 change, not per retry/no-op.

| Column | Proposed definition |
|---|---|
| id | BIGINT UNSIGNED AUTO_INCREMENT PK |
| class_id | BIGINT UNSIGNED NOT NULL, fk_acc_class RESTRICT -> activity_classes.id |
| actor_user_id | BIGINT UNSIGNED NOT NULL, fk_acc_actor RESTRICT -> users.id (TP-R02) |
| operation | TINYINT UNSIGNED NOT NULL: exceptional_create=1,reschedule=2,substitute=3,cancel=4 |
| reason | VARCHAR(500) NOT NULL; application UTF-8/trim/nonblank |
| before_revision | BIGINT UNSIGNED NULL only for creation |
| after_revision | BIGINT UNSIGNED NOT NULL |
| before_starts_at / before_ends_at | DATETIME NULL only for creation |
| after_starts_at / after_ends_at | DATETIME NOT NULL |
| before_status | TINYINT UNSIGNED NULL only for creation, otherwise 0 |
| after_status | TINYINT UNSIGNED NOT NULL, 0 except cancel=2 |
| is_compensable | TINYINT UNSIGNED NULL for non-cancel, explicit 0/1 for cancel (exceptional 0) |
| occurred_at | DATETIME(6) NOT NULL UTC server time |

uq_acc_class_revision UNIQUE(class_id,after_revision) also indexed history protection prefix; ix_acc_actor(actor_user_id,id). Named CHECKs: chk_acc_operation (1..4), chk_acc_reason (CHAR_LENGTH 1..500), chk_acc_after_interval (end>start), chk_acc_before_shape (create all before fields NULL; others explicitly NOT NULL, before status 0/end>start), chk_acc_revision (valid safe range, create after1, others before>=1 and after=before+1), chk_acc_transition (cancel after2, others after0), chk_acc_compensation (cancel non-null 0/1, other NULL), chk_acc_unchanged_interval (substitute/cancel interval unchanged). Verify actual DDL and null cases. Cross-row invariants (class kind/identity, changed set/time, creation before absent, old/new match locked row) verified by Action and tests. No duplicated group/slot/week/schedule: immutable class FK and retained provenance authoritative, F02 cannot rewrite provenance after first manual event. Creation before absent. Insert-only owning code, no edit/delete API; not a claim of DB administrator-proof immutability or trigger. RESTRICT real references.

### 24 — create_activity_class_change_trainers_table

Normalized immutable before/after sets, not JSON-only Employee identifiers.

| Column | Proposed definition |
|---|---|
| id | BIGINT UNSIGNED AUTO_INCREMENT PK |
| change_id | BIGINT UNSIGNED NOT NULL, fk_acct_change RESTRICT -> activity_class_changes.id |
| employee_id | BIGINT UNSIGNED NOT NULL, fk_acct_employee RESTRICT -> employees.id |
| was_assigned | TINYINT UNSIGNED NOT NULL 0/1 |
| is_assigned | TINYINT UNSIGNED NOT NULL 0/1 |

uq_acct_change_employee UNIQUE(change_id,employee_id); ix_acct_employee(employee_id,change_id); chk_acct_membership both flags in 0/1 and at least one true. One union row per distinct before/after Employee, <=20/event, creation <=10. Cancel/reschedule same sets; substitute exact delta. Verify counts and sets. No names, contracts, salaries, phone or delivery evidence. Former trainer FK retains true historical reference after live link removed; historical-only assignment does not prevent deactivation or changing contracts when no current/future nominal/actual obligation exists.

### 25 — create_activity_class_command_receipts_table

One immutable successful outcome per actor/operation/context/key, including no-op. Separate from history so no-op never becomes an actual change/protects a disposable class.

| Column | Proposed definition |
|---|---|
| id | BIGINT UNSIGNED AUTO_INCREMENT PK |
| actor_user_id | BIGINT UNSIGNED NOT NULL logical historical scope identifier, not live FK |
| operation | TINYINT UNSIGNED NOT NULL same 1..4 |
| context_id | BIGINT UNSIGNED NOT NULL, group ID create/class ID others; logical scope, not FK |
| key_hash | BINARY(32) NOT NULL SHA-256 canonical UUID |
| request_hash | BINARY(32) NOT NULL SHA-256 canonical normalized request v1 |
| target_is_exceptional | TINYINT UNSIGNED NOT NULL 0/1, create=1 |
| result_class_id | BIGINT UNSIGNED NULL, required positive only create |
| occurred_at | DATETIME(6) NOT NULL UTC |

uq_accr_scope UNIQUE(actor_user_id,operation,context_id,key_hash). CHECK positive scope IDs, operation 1..4, kind 0/1, create exceptional and non-null positive result ID, others result NULL. No raw body/key/reason/current resource/session/token/status/message copy; operation defines deterministic 201/200 and message key, create stores result ID. No pending/failed receipt. Insert after verified effects in same transaction before commit. **Logical numeric scope/result/actor identifiers deliberately without FK**, because a no-op must not block later genuine pristine class deletion or actor hard deletion. Actual history has real RESTRICT FKs. Never reuse/reset IDs. Replay of committed no-op returns original acknowledgement even if disposable class subsequently removed, not current state. Proposed permanent successful receipts incl no-op (no expiry/purge/cron); linear storage tradeoff, measure bytes, review retention before any future purge. One exact indexed lookup/insert, no in-memory cache. This is a proposed retention and FK policy, not implicitly authorized by spec.

### Safe schema evolution and compatibility

- Verify actual FK types, engine, CHECK enforcement and names, index uniqueness/ordered columns/types/defaults/nullability; native positive and invalid inserts including NULL/0/overflow, FK 1451, unique 1062. Upgrade populated exact 21-migration baseline: all previous row sets unchanged except added revision=1; preserve old cancelled/exceptional fixtures, no invented events. Old constraints intact. Each DDL implicit commit; do not claim migrations atomic as group. Partial failures require reviewed forward recovery, no destructive down.
- Existing ActivitiesGroupsActivation checks exact five table signatures and class columns: adding revision would break old checker. Proposed explicit profiles: genuine legacy21 (no F04 columns/tables/records/marker) for earlier stage/historical tests, or full exact25 with all four records and correct signatures. Any partial/wrong/marker-schema mismatch fails closed in affected paths. Reuse one reviewed schema readiness check per owning gate; no per-row metadata or cross-request cache. Do not accept arbitrary extra columns. Complete schema without F04 marker keeps prior owner operations working, revision/protection active independent of grants; F04 commands denied until marker. Genuine pre-F04 stage retains legacy resource and dependency contract for historical tests only. Full F04 class resource revision always present on complete schema. Existing F03 permission remains independent of F04 marker. No new code production service until complete validated schema; old binary not assumed compatible after ALTER. Separately reviewed maintenance stop traffic/backup/migrate/deploy compatible code/verify/provision/reopen, actual host compatibility and recoverability. No production operations authorized.
- Add exactly three tables to guarded test fixture reset scope, child-first dependency order, explicit verified disposable database only; review reset/DDL scope in tasks before execution. No new production backup/config or reset.

## TP04 — Revision projection, F02 protection and owner dependencies

ActivityClassesQuery explicit actual COLUMNS (detail, actual-only, mixed hydration), expected pseudo-row in hydrateMixed: add revision only. Actual positive safe JSON integer, expected null. No extra fields/history/filter/sort or per-row query. Preserve 31-day local range, 20k mixed cap, identity suppression globally, ordering/pagination, read-only primary REPEATABLE READ snapshot with coherent class+trainer+revision. Actual-only <=3 domain SELECTs, detail <=2, mixed <=48; no extra domain write/lock. Readiness separate. Update exact F03 shapes only for approved addition; preserve staged earlier tests.

- ClassGenerationService::loadLocked: exact revision and indexed manual-history EXISTS or batched <=500 lookup (no all-history hydration). Preserve before/after comparisons. If desired matches all actual facts/provenance, retain protected exact row. If automatic plan would change/remove protected facts, reject GROUP_HAS_DEPENDENCIES before DML, even restored-to-nominal. If original schedule reference would be disposed, reject rather than rewrite. In UpdateActivityGroupAction check proposed group start/end against actual dates of all affected protected rows even if prior nominal version changes; protect cancelled/exceptional/elapsed/completed as before. Allow unrelated safe metadata/other edits; retain 1000 identity/20000 assignment caps.
- DeleteActivityGroupAction reject protected/exceptional/cancelled/elapsed classes explicitly before DML; only genuinely pristine future ordinary rows with no history disposable. FK last defense not normal flow. No cascade; preserve group/activity owner protection.
- F02 ClassGenerationService::persistLocked currently updates actual class attributes only when schedule/time changed; include trainer-only changes in changed IDs and bump revision once in guarded batched UPDATE, preserve chunk500 exact row counts, final verify old+1 for changed, unchanged retained, 1 inserts. F02 auto reconcile writes no manual events. F03 insertion default1; replay/no-op zero class/history/receipt DML. No updated_at optimistic token.
- TrainerAssignmentGuard::hasAssignment currently checks ends_at but not status. Exclude cancelled actual class from forward stop/contract guards; preserve in-progress/future noncancelled facts; nominal reservations unchanged (R03). Employee deletion remains blocked by all historical real live/new history FK references; indexed explicit history lookup under Manager/Employee lock, EMPLOYEE_REFERENCED; precise known FK fallback only. Historical-only references do not block stop/contract edit. Identity DeleteUserAction existing protected FK mapping: narrowly register fk_acc_actor; actual historical actor cannot hard-delete, may deactivate, existing self/founder/role/other guards intact. Receipt-only/no-op no new actor restriction. Preserve rollback of role/session detach on restrictive delete, verify safe actual error code. No broad delete prohibition. Later owner integration reuses invariants.

## TP05 — Transaction, lock ordering, replay and actual effects

Reuse ActivityMutation outer transaction, permanent IdentityMutex Manager row, CurrentStaffMutation live check, 5s innodb_lock_wait_timeout, one attempt, known-commit result exposure, restoration/disconnect/unknown outcome handling. Add exact four capability whitelist and F04 activation/result-return branch, not broad F03 permission reuse. Actor from authenticated locked staff context, never submitted. No nested transaction/read replica/external side effect. Existing owner writers participate.

1. Transport/auth/session/current capability, read readiness and strict body/header; no target read before authority. Begin owning transaction, Manager -> live actor/role/capability/session -> F04 marker/prerequisites. Derive actor, op and trusted scope.
2. Exact scoped committed receipt lookup primary, under Manager. Hit: validate normalized input/hash (conditional cancel via stored kind); same returns saved semantic success before target/state/revision/eligibility, including later deleted no-op target; different valid canonical input 409. Current auth/activation always before lookup. No class/Employee reads for replay. Missing key discovery under Manager, avoid early missing-key gap lock before owner locks; recheck exact receipt at final position before insert, DB unique invariant. No unsafe automatic retry.
3. New command: discover class group under Manager if existing target; lock parent Activity -> Group; discover current class/live trainer IDs (10+sentinel) and submitted set; lock sorted distinct union <=20 Employee rows, then class and links, verify current ownership/discovery/revision. Lock relevant date-covering contracts and only relevant conflict rows deterministically. No all-group history lock. Global Manager serializes disjoint groups intentionally.
4. Capture clock after owner locks; scheduled, original target future, current expectedRevision, group dates and new destination limit; identical reschedule or sorted set with current revision successful no-op (receipt only), skip unchanged-assignment requalification. Cancel not a new assignment, no new contract/overlap checks, retain trainer links. Changed assignment/time recheck desired/retained full set and conflicts. Before first domain write recapture now after long reads; reject passed start or invalid changed date/horizon reference (safe explicit retry) rather than mutate stale validated facts. Check original and destination future. No-op must still pass current state/revision/cutoff.
5. Build and validate expected before/after; exact class/link/history/receipt DML, verify affected counts and old/new facts, insert receipt last under same transaction. Result exposed only known commit. Late failure rollback all. Native 1205/1213/outage/uncertain acknowledgement use safe 503, no automatic replay. If lost response after commit same key resolves receipt; if rollback known same key may execute after validation. Unexpected constraint/fault 500, narrow recognized 409 only after proven rollback. Impossible receipt unique race handled safely without auto mutation; explicit same-key retry, verify actual code mapping.
6. Restore session timeout or discard uncertain PDO; preserve known commit despite diagnostic/restore failure. SensitiveQueryScope and sanitized errors for reasons/hashes/SQL binds/Employee data; safe X-Request-ID. Instrument synthetic shapes/counts, not private payloads.

### Canonical fingerprint

Version1 canonical JSON tuple [version,actor ID,operation,context ID,normalized body with fixed field order]; exact integer/boolean/null types, sorted trainerIds, normalized trimmed reason once, canonical date/time, expectedRevision included. No floats, request ID, raw header or current time. Encode UTF-8 with JSON_THROW_ON_ERROR and UNESCAPED_UNICODE/UNESCAPED_SLASHES; hash SHA-256 binary. UUID hash exact canonical lowercase bytes. Exceptional cancel omit/false canonical false, ordinary boolean mandatory even replay. Invalid field ->422; same scoped key with different valid hash ->409. Reusing key with other actor/op/context independent by design. Same-key replay with revoked authority denied 401/403/419 as appropriate, no receipt probe. No raw body/key persisted.

### Exact effects

| Scenario | Actual class DML | Live links | History | Receipt |
|---|---|---|---|---|
| Exceptional create | INSERT scheduled, revision1, null schedule/slot/week | 1..10 INSERT | 1 event, before absent, <=10 union links | INSERT with result id |
| Reschedule changed | UPDATE time/revision/updated_at; retain identity/provenance | none | 1 event, same set | INSERT |
| Substitute changed | UPDATE revision/updated_at | exact removed DELETE/added INSERT, common IDs unchanged | 1 event before/after union | INSERT |
| Cancel | UPDATE status=2/revision/updated_at; time/identity retained | none | 1 event, compensation bool/same set | INSERT |
| Identical current-revision reschedule/substitute | none | none | none | INSERT |
| Committed replay | none | none | none | none |
| Invalid/stale/conflict/failed | zero committed | zero committed | zero committed | zero committed |

No generic delete/reopen, template edits, arbitrary fields or out-of-scope side effects. Compensation history is authoritative, future owner lookup by class/revision; no entitlement/pay/attendance writes. Verify one event exact counts/sets/fingerprint and unchanged other facts, rollback any mismatch.

## TP06 — Eligibility, time and bounded exact conflicts

One actual candidate, not F03 missing-only generation. Existing GroupCalendar configured IANA local/UTC, no overnight, strict future, group inclusive dates, 12 calendar months from server today (leap clamp) for new exceptional/reschedule destination; no ordinary 60-day cap. Cancel/substitute of already persisted future target no destination cap. Disabled group/activity/subscription mode allowed under approved continuing-obligation rules, expired/out-of-period rejected. No enrollment. Reschedule all retained trainers at new date, substitute full desired set at actual date, exceptional selected set. TrainerEligibility::snapshotLocked(ids,date,date,6000), existing finite date coverage semantics, no job/login/pay filter; missing submitted ID 422, inactive/wrong attendance/uncovered date business conflict.

Two independent paths for changed/new candidate:
- Actual same-group and selected trainer across groups primary current locking reads using existing ix_ac_group_start and ix_act_employee_class etc.; noncancelled status, starts_at < candidateEnd AND ends_at > candidateStart, exact target actual ID only excluded on reschedule/substitute. Include exceptional/moved/disabled/in-progress retained actuals. Adjacent allowed, no broad group exclusion, no history scan.
- Nominal one local date/weekday, same-group all applicable effective slots; other-group slots joined to applicable selected trainer memberships and group operating dates. Preserve conservative raw effective reservation F02/F03 policy even if actual moved/cancelled/substituted-away; no suppression-based waiver. Exact own ordinary group/slot/original Sunday week self-exclusion only. Move to another week cannot exclude same slot key in destination week; exceptional has no nominal self. Preserve split-week/effective boundary behavior; explicitly test potentially redundant raw reservations instead of silently freeing them. Resolve relevant local intervals strictly (DST ambiguity/nonexistent conflict), no global horizon enumeration. Cancel/no-op add no new obligations, no requalification. Actual cancellation releases actual interval only, nominal reservation remains; owner guards serialize all changes.

| Scope | Proposed hard bound |
|---|---:|
| Actual classes per command | 1 |
| Old/new trainer union | 20 |
| Current or desired set | 10 each |
| History trainer rows/event | 20 |
| Finite date contract rows | 6000 total |
| Relevant nominal rows across paths | 20000 total |
| Relevant actual overlap rows across paths | 20000 total |
| Candidate comparisons/visits | 80000 |
| F02 history protection | prior 1000 identities/20000 assignments, chunks500 |
| F03 read | existing 31 days/20k mixed/per-stage caps |

Use LIMIT remaining+1 sentinel and incremental work checks, indexed EXISTS for conclusive conflict, no silent truncation/false success. Return existing GROUP_GENERATION_LIMIT 409 for exhausted work (review exact Arabic message); no new code just for rename. Physical scan can exceed returned rows: record native plans/handlers; no claim SQL LIMIT bounds physical scan. No new/forced existing-table overlap indexes, lock redesign or limit change without evidence and separate approval.

## TP07 — Error handling, localization, privacy

Shared ApiResponse/BusinessException; 401/403/419 current transport/authority, 404 authorized missing target, 422 malformed input/header/conditional fields/nonexistent submitted trainers, 409 known state:
- CLASS_STATE_CONFLICT: not scheduled/future/valid destination or terminal; Arabic candidate "لا يمكن تعديل الحصة في حالتها الحالية."
- CLASS_REVISION_CONFLICT: stale; "تم تعديل الحصة، يرجى تحديث البيانات والمحاولة مرة أخرى."
- IDEMPOTENCY_CONFLICT: changed canonical payload; "تم استخدام مفتاح الطلب ببيانات مختلفة."
- Reuse existing GROUP_LOCAL_TIME_CONFLICT, GROUP_SCHEDULE_CONFLICT, TRAINER_SCHEDULE_CONFLICT, GROUP_HAS_DEPENDENCIES, GROUP_GENERATION_LIMIT and real trainer coverage/date codes. Resolve exact field/state error mapping with inspected implementation before coding; no unrelated exception classes. Safe revision overflow conflict, corrupt persisted shape fault.
- Known Employee/User FK RESTRICT mapped narrowly to actual owner error, not broad 1451. Receipt 1062 exact scope classification only after rollback; unrelated constraints 500, unknown commit not duplicate conflict. Confirmed timeout/deadlock/outage/unknown commit -> existing safe 503; no auto mutation retry. Unexpected fault 500 with correlated redacted logs; known commit not reinterpreted by restore/log failure.
- Arabic translation keys and stored aliases, no automatic translation of user reason. No raw reason/history/hash/SQL binds/private staff or contract in ordinary API/error/logs. SensitiveQueryScope as existing, sanitized exception diagnostics, test-only observation shape/count and native failure without turning private query log on. No new PII exposure.

## TP08 — Permission definitions and staged activation

Separate ActivityPermissions EXCEPTION_CATALOGUE and exceptionKeys(), do not expand prior classKeys()/CLASS_RECEPTION.

| Capability | Arabic alias | Manager | Reception |
|---|---|---:|---:|
| activities.classes.store_exceptional | إضافة حصة نشاط استثنائية | Yes | No |
| activities.classes.reschedule | تغيير موعد حصة النشاط | Yes | No |
| activities.classes.substitute | تغيير مدربي حصة النشاط | Yes | No |
| activities.classes.cancel | إلغاء حصة النشاط | Yes | No |

PermissionCatalogue exact 56, prior aliases/keys, nine essentials unchanged. Independent actual custom-role grants, no implication from show/store, no role bypass. No new Select; existing groups/trainers providers remain separately permission-controlled. Proposed marker activities.class-exceptions.v1 in identity_feature_provisions; ActivitiesClassExceptionsActivation, ActivityClassExceptionsCatalogueGrants, ProvisionActivityClassExceptionsCatalogueAction/Command, candidate CLI identity:provision-activity-class-exceptions (confirm actual convention). F03 marker/prior prerequisites, exact full25 schema incl constraints, primary checks after authority and again under Manager/live session. Fail closed for missing/incoherent marker/partial schema, no cached readiness. Prior F02/F03 don't require F04 grants but protect actual full-schema refs independent of marker.
- Fresh seeder explicitly completes earlier stages then new four Manager grants+marker in same transaction; Reception defaults unchanged. Existing seed adds definitions only; explicit provision after prerequisites/actual viable staff/zero direct grants/roles and exact definition aliases; add only missing four Manager links, verify before+new set. No alias/reset/custom role/old grant changes or regrant after marker. Earlier stages' aggregate-minus-own logic must be corrected narrowly to stage-specific expected prior/default keys; 56 definitions cannot prematurely require F04 grants. Preserve all staged prior activation/replay checks.
- Reuse native Manager lock/5s timeout/one owned transaction/no auto replay of uncertain provision, marker-based explicit rerun, postcommit cache invalidation and safe diagnostics. Test fresh/upgrade, missing partial schema, unknown definitions, alias/custom role, revoked default, uncertain commit and shared cache. No new Identity migration or real grant.

## TP09 — Real schema, fault, security and regression verification

Guarded disposable MySQL8 strict UTC, native independent PHP/Sanctum HTTP sessions, CSRF, PDO and real Manager barrier; not SQLite proof. Existing 845 baseline tests retained with only approved shape/inventory changes. Candidate test names:
| Suite | Coverage / AC |
|---|---|
| ClassExceptionsInputTest/Calendar | strict raw/header/escaped keys, max/+1, Unicode 500/501, conditional cancel, time/DST, date cutoff, disabled/expired; auth first (01,02,04,08) |
| ClassExceptionsSchemaTest/ForwardMigrationTest | populated 21->25 exact old facts, revision1, CHECK/FK/unique incl null/overflow, no-op receipt doesn't protect class, partial/failure schema, no destructive down (14,16,17,19) |
| ClassExceptionsActionsTest | all four real actions, exact id/revision/links/history, compensation bool, no-op/terminal/restore-to-nominal, zero out-of-scope writes (03–07,11,13) |
| ClassExceptionsConflictTest | same group/trainer, actual vs nominal/moved/cancelled/disabled, exact self original week, cross-week same slot blocked, split week, adjacency, finite eligibility, exact caps+1 (08–10,18) |
| Existing GroupsClassGeneration/GroupsApi/GroupsConcurrency | protected restore-to-nominal, dates/slot/version/delete blocked as needed, unrelated safe edits, F02 time/trainer-only revision and genuinely disposable cleanup (11,15,19) |
| Existing ClassesRead/Calendar/Api/Concurrency/Fault/Performance | revision actual/null expected, snapshot consistency, moved/cancelled suppression and exceptional/substituted facts, sync/replay no old DML, prior auth/caps (12,19) |
| ClassExceptionsHttpTest/Provisioning/IdentityScope | independent permissions, custom role, CSRF/session/real method, replay, no-op, schema stages, one-time marker, exact inventory/cache, privacy/Arabic (01,02,13,16,17,19) |
| ClassExceptionsConcurrencyHttpTest | same key same/different payload, same revision different keys/commands, overlap create, reschedule vs sync/group edit/delete, substitute vs Employee/Contract, cancel vs owner, disjoint groups, role/session revoke waiting, midnight/start cutoff (04,09–15) |
| ClassExceptionsFaultHttpTest | actual 1205/1213, late link/history/receipt failure, 1452/1062, real precommit disconnect, lost commit ack/postcommit restoration, exact rollback and same-key recovery (13–16) |
| ClassExceptionsPerformanceTest | TP10/11 actual guarded scale and bounded metrics (18) |
| Existing Identity/Employees/Contracts and full suites | actual actor/former trainer RESTRICT, no-op no dependency, historical-only stop/contract allowed if no actual/nominal obligations, cached/uncached scope (10,16,17,19) |

Native races with both acquisition orders for relevant owner conflicts, actual independent sessions/processlist/barriers, exact winners/losers and unchanged other rows. Same-key after now changed/cancelled/elapsed and after no-op-only disposable class deleted, revoked authority denies prior receipt. Sorted trainer set equivalent, exceptional omit/false equivalent, changed valid reason/revision conflict, different-key stale even identical desired state, cancelled new key conflict. Failure injection after actual class write, old link removal/new link, history header/links, before/after receipt; zero partial writes, no retry, exact old facts and real committed result. Header-collapse limitation measured honestly. Verify native commit/rollback/restoration/outage redaction. No private payload logs. All Not Run.

## TP10 — Performance fixtures and budgets

Baseline #335 at 100k dedicated/Foundation wide mixed P95 1162/1346ms, full sync 686/765ms, partial 794/830ms, Manager max ordinary hold 637/680ms, managed 48/36 MiB, RSS up to136.45 MiB. Not production SLA. Progressive synthetic 20 activities/100 groups/5k classes, 100/250/25k, 200/500/100k classes. Skew actual trainers, many retained versions, 10 trainers/class, exceptional/moved/cancelled, dense ranges. Selected histories 0/1/5 changes; separate 100k/500k event and 1m trainer-history stress profiles (consistent FK/revision/legitimate shapes, not a Cartesian multiplication). 100k receipt profile incl no-ops/hot contexts. Record actual fixture counts and table/index bytes; if capacity not enough report blocker and review, no fake pass.

- Native real requests for all four effects, no-op/replay/stale/conflict, legal cap/+1, late rollback, same-key and competing-revision pair, disjoint group and owner wait, actual timeout and explicit recovery. Exact rows/links/events/receipts, unchanged old facts. Target <=25 domain SELECTs per new command excluding fixed auth/readiness metadata, replay <=2 receipt domain SELECTs/no target or eligibility/DML. Measure actual, not promise. F02 batched history check and 1000-class reconciliation/delete workloads, exact trainer-only revision update; preserve caps. F03 <=3 actual index/<=2 detail/<=48 mixed, 31-day/20k cap, no N+1. Compare same workload baseline, no speedup claim across different workloads.
- Capture wall, domain vs readiness/auth query counts, native Manager wait/hold, commit/rollback, handler ops/returned rows, PHP managed <=96 MiB target under128 MiB guard, separate OS RSS. Actual bound EXPLAIN/ANALYZE when supported on receipt unique, history existence, former trainer FK, actual conflicts, finite contracts and nominal join. Label native locked vs nonlocking equivalents; disclose unsupported exact attempts. Handler counters not exact rows_examined; LIMIT not physical scan bound. Repeat read samples median/P95 with n, write small samples individual/range not P95. Measure MySQL/PHP versions, runner variance. Investigate genuine slow/scan/lock/memory regression before proposing index/limit/architecture change; no production SLA or hidden test skip.

## TP11 — Release and operational risks (separate authorization)

Shared Manager serializes disjoint groups; trainer overlap physical scan may remain; revision ALTER may require metadata lock/rebuild depending actual host/version; receipts/history linear growth and true history restrict actor/trainer deletes; old exact schema guard needs staged compatibility. Benchmark before any further index/lock redesign. Verify hosting MySQL compatibility/resources/RSS, mixed-user real load, lock behavior, daily hosting-managed backup and tested restoration, maintenance rollout and controlled permission activation separately. No production operation/deployment or main merge. Schema readiness not proof of production capacity.

## TP12 — CI, inventory and approval

Retain eight mandatory CI jobs and guarded native preflight scope, add focused F04 steps in Classes job and relevant Groups/Employees/Contracts/Identity/full Foundation, discovery gates and exact evidence; no ninth job absent measured need. Inventory 25 migrations, 65 routes, 56 definitions, 20 Select keys, nine essentials, only three new actual tables and revision. No out-of-scope route/package. Populated upgrade/constraints, Composer validate/platform/locked audit, Pint, cached/uncached scope, module CLI and previous full suite. Update prior exact assertions only for approved changes and explicit historical profiles, not disable/weaken tests. All 19 ACs Not Run; map ACs to ordered tasks only after plan approval. Final docs PR #33 mandatory CI exact head and explicit merge approval, then implementation branch from verified develop, Draft PR, actual test evidence, Ready for Review on exact green checks, explicit implementation merge and verified merged tree.

### Approved CI security-tooling amendment — 2026-12-12

2026-12-12 (Africa/Cairo): user explicitly approved separating the existing Laravel Pint development tool onto PHP 8.3 while keeping application and all PHPUnit/native application checks on PHP 8.2, preserving every security check and prohibiting merge/deployment. No application runtime/package expansion. Root Composer manifest/lock remove only the existing Pint dev dependency; independent tools/pint/composer.json and composer.lock constrain PHP ~8.3.0 and secure existing Pint >=1.32.2 <2.0. Both locks must be generated by actual Composer on their real runtimes, validated, installed with platform verification and audited without ignores. Keep all eight mandatory CI jobs and all existing test/Pint targets. Install/audit tooling using PHP 8.3 before switching default PHP back to 8.2; explicit version-checked php8.3 invocation for Pint only. Add root and tool locked audits in each existing job. No bypass, no production tool installation or new application dependency. Use a temporary read-only PR-34-only resolver without DB service/persisted checkout credentials; inspect exact emitted root patches and new tool lock, verify Git blob hashes and package inventory, remove resolver when committing locks. During lock generation the normal CI must fail closed if the tooling lock is absent. New formatter behavior and actual full CI still require review; do not mark T13–T17 done until native evidence. All 19 ACs Not Run. No merge/deployment.

### Technical decisions — explicitly approved TP-R01–R08 (2026-12-09)

| ID | Approved technical decision |
|---|---|
| TP-R01 | Four forward migrations: revision, changes, change trainers, receipts; three new tables; exact constraints and no destructive down. 25/65/56/20/nine inventory. |
| TP-R02 | Immutable normalized history with real class/User/Employee RESTRICT refs, before/after sets and compensation only in history; actual referenced actor/former trainer hard-delete blocked, deactivation governed by existing rules. |
| TP-R03 | Separate scoped permanent successful receipts incl no-op, canonical UUID v4 + hashes, exact actor/op/context uniqueness, logical numeric actor/context/result without FKs to avoid false no-op dependencies. Replay before state after authority/activation/validation; no purge/platform/job. |
| TP-R04 | Integer revision default1 JS-safe max, increment on all actual changes incl F02 trainer-only; add only revision to full-schema resource (expected null), no history API, no-op retains revision. |
| TP-R05 | Current Manager/current-staff/parent/group/sorted Employee/actual class lock order, one transaction, bounded one-date eligibility and actual+nominal conflict, exact self-exclusion and conservative reservation, native rollback/replay. |
| TP-R06 | Exact native JSON/header/conditional cancel/reason/response/error proposal, bound and overflow handling; no-op state/revision checks but skip unchanged requalification. |
| TP-R07 | Independent marker/four Manager-only defaults, exact legacy/full schema stages and partial fail closed, no prior grant drift; review maintenance separately. |
| TP-R08 | Proposed caps, synthetic real benchmarks incl history/receipts/lock/memory, all native/privacy/regression CI; no unmeasured overlap index/architecture change. No implementation before tasks/docs approval. |

Next: review the prepared [tasks.md](tasks.md), AC01–AC19 traceability and exact expanded guarded fixture scope. No implementation before explicit tasks review, exact docs-head CI, explicit docs merge and separate scoped implementation approval. New destructive reset requires separate authorization under workflow; no code, migration execution, real grants or deployment.
