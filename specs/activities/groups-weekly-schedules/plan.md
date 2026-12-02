# Activities F02 — Groups & Weekly Schedules | Technical Plan

> **Status:** User requested continuing to the task-planning stage on 2026-12-02 following review of this technical plan. BR01–BR12 and latest job-independent trainer eligibility are approved. TP-R01–R09 are the reviewed design basis for [tasks.md](tasks.md); retain the explicit review/verification gates, especially candidate DDL and technical bounds. No separate implementation, migration, production, or merge authority inferred.
> **Baseline:** develop `c3488000c9d90c27ef4783d46998a3958274eb8e`, Employees Contracts implementation merged PR #26. Closure [PR #27](https://github.com/m-hassan00096/kids-area-api/pull/27) open, `9925992bb637f374f9048c177daec86edf74d69c`, CI 46758320896 successful. Documentation [PR #28](https://github.com/m-hassan00096/kids-area-api/pull/28), reviewed head `e79dc67152a8b56d3cc2ca51af3202fbcbcd8fa9`; prior docs CI 46875596536 in progress at inspection. No merge inferred. Expected baseline 16 migrations, 52 routes, 43 permission definitions, 17 selectors, nine essential last-manager capabilities.
> **Sources:** [spec](spec.md), [Activities](../../../docs/03-modules/activities.md), [Employees](../../../docs/03-modules/employees.md), [architecture](../../../docs/01-architecture/backend-architecture.md), [API](../../../docs/02-standards/api-standards.md), [DB](../../../docs/02-standards/database-standards.md), [Code](../../../docs/02-standards/code-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Localization](../../../docs/02-standards/localization-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md).
> **Scope:** Laravel 12, installed PHP/MySQL8/InnoDB, one location, shared hosting. No additional packages, job-title change, old-table structural change, queue/cron/Redis/worker, generic repository/event engine, subscriptions, child attendance, actual trainer delivery, payroll or financial feature. F03/F04 remain separate.

## 1. Current source inspection and implementation boundaries (TP01)

Existing source inspected at the exact reviewed branch above (application tree is unchanged from develop). The earlier catalogue and employee contracts are implemented; the following groups additions are not.

| Actual source | Planned limited change |
|---|---|
| Activities/app/Services/ActivityMutation.php | Reuse current transaction/outcome handling; extend exact allowed capabilities for groups, preserve 5-second wait, live authority, unknown outcome/no retry, safe connection restoration. No new global lock framework. |
| Activities/app/Actions/DeleteActivityAction.php | Real group dependency guard after activity row lock, map restrictive FK 1451 only for known dependency. Preserve catalogue CRUD semantics; status/mode change never cascades or rewrites existing groups/classes. |
| Activities/app/Http/Middleware/RequireActivitiesCapability.php; routes/api.php | New group-target admission middleware or small exact extension without changing catalogue behavior; permission before lookup; preserve canonical target ID and route cache. |
| Activities/app/Queries/ActivitiesQuery.php; ActivityMutationRequest.php | Follow explicit validated raw JSON and read-only snapshot / Spatie allowlist patterns; no copied unrelated fields. |
| Employees/app/Enums/AttendanceType.php; Models/EmploymentContract.php; Support/ContractState.php | Reuse CLASS_ATTENDANCE=2 and active status=1; inclusive date terms, configured business timezone; no job, user, or pay-type predicate. |
| Employees/app/Services/EmployeeMutation.php; ContractOverlapChecker.php | Existing Manager/current actor/session/job/Employee/contract lock sequence is authoritative. Add bounded dependency validation within the same transaction, without nested HTTP action, broad HR access, or new Employee/contract tables. |
| Employees/app/Actions/UpdateEmployeeAction.php, DeleteEmployeeAction.php, Create/Update/Delete/TerminateEmploymentContractAction.php | Protect real assignment refs, validate final proposed coverage including atomic predecessor replacement; preserve notes/pay-only, job-only and existing account/photo/last-manager behavior. |
| Identity/app/Services/IdentityMutex.php; CurrentStaffMutation.php | Same permanent Manager row mutex, existing live role/session validation; no role-based privilege bypass. |
| Identity/app/Support/PermissionCatalogue.php; Actions/SeedIdentityCatalogueAction.php; Services/EmploymentContractsActivation.php and CatalogueGrants equivalents | Add five real capability definitions and one-time feature readiness/grant marker using existing identity_feature_provisions. No extra marker table. |
| Activities/Employees service providers; app/Services/Select/SelectRegistry.php | Register three real providers with existing all-or-nothing auth/readiness callbacks, no changes to shared envelope or option cap. |

Read exact develop again after closure/approval; inventory installed migrations, package versions, route/cache, permission keys, seed prerequisites, existing test scope. If source changed materially, revise plan rather than assuming stale facts. No implementation changes from this documentation.

## 2. Persistence and migrations (TP02)

Five forward migrations, one CREATE each, proposed suffixes 000017–000021 following 000016: create_activity_groups_table, create_activity_group_trainers_table, create_activity_group_schedules_table, create_activity_classes_table, create_activity_class_trainers_table. Candidate prefix 2026_12_02; verify unused actual names before code. No grant/data writes in DDL and no edits to applied migrations. Validate actual MySQL >=8.0.16 compatible 8.x, strict SQL mode, InnoDB, selected fixture schema, UTC session, compatible parent BIGINT UNSIGNED, collation and FK/check syntax before running. One-way reviewed migration pattern as prior features; no automatic drop/down or destructive reset on unknown/live DB, and no implicit approval of production schema deployment.

### Candidate DDL — exact shape for review and guarded preflight

```sql
CREATE TABLE activity_groups (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 activity_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci NOT NULL,
 capacity INT UNSIGNED NULL,
 start_date DATE NOT NULL,
 end_date DATE NULL,
 is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NULL,
 updated_at TIMESTAMP NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_ag_activity_name (activity_id,name),
 KEY ix_ag_activity_active (activity_id,is_active),
 CONSTRAINT fk_ag_activity FOREIGN KEY (activity_id)
   REFERENCES activities(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT chk_ag_name CHECK (CHAR_LENGTH(TRIM(name))>0),
 CONSTRAINT chk_ag_capacity CHECK (capacity IS NULL OR capacity>0),
 CONSTRAINT chk_ag_dates CHECK (end_date IS NULL OR end_date>=start_date),
 CONSTRAINT chk_ag_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE activity_group_trainers (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 group_id BIGINT UNSIGNED NOT NULL,
 employee_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 effective_to DATE NULL,
 created_at TIMESTAMP NULL,
 updated_at TIMESTAMP NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_agt_version (group_id,employee_id,effective_from),
 KEY ix_agt_group_period (group_id,effective_from,effective_to),
 KEY ix_agt_employee_period (employee_id,effective_from,effective_to),
 CONSTRAINT fk_agt_group FOREIGN KEY (group_id)
   REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_agt_employee FOREIGN KEY (employee_id)
   REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT chk_agt_period CHECK (effective_to IS NULL OR effective_to>effective_from)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE activity_group_schedules (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 group_id BIGINT UNSIGNED NOT NULL,
 slot_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 day_of_week TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL,
 end_time TIME NOT NULL,
 effective_from DATE NOT NULL,
 effective_to DATE NULL,
 created_at TIMESTAMP NULL,
 updated_at TIMESTAMP NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_ags_version (group_id,slot_key,effective_from),
 UNIQUE KEY uq_ags_group_id_slot (group_id,id,slot_key),
 KEY ix_ags_group_day_period (group_id,day_of_week,effective_from),
 CONSTRAINT fk_ags_group FOREIGN KEY (group_id)
   REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT chk_ags_day CHECK (day_of_week BETWEEN 0 AND 6),
 CONSTRAINT chk_ags_times CHECK (
   start_time>='00:00:00' AND end_time<'24:00:00'
   AND end_time>start_time
   AND SECOND(start_time)=0 AND SECOND(end_time)=0
 ),
 CONSTRAINT chk_ags_period CHECK (effective_to IS NULL OR effective_to>effective_from)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE activity_classes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 group_id BIGINT UNSIGNED NOT NULL,
 schedule_id BIGINT UNSIGNED NULL,
 slot_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 occurrence_week DATE NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 status TINYINT UNSIGNED NOT NULL DEFAULT 0,
 is_exceptional TINYINT UNSIGNED NOT NULL DEFAULT 0,
 created_at TIMESTAMP NULL,
 updated_at TIMESTAMP NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_ac_occurrence (group_id,slot_key,occurrence_week),
 KEY ix_ac_schedule (group_id,schedule_id,slot_key),
 KEY ix_ac_group_start (group_id,starts_at),
 KEY ix_ac_start_status (starts_at,status),
 CONSTRAINT fk_ac_group FOREIGN KEY (group_id)
   REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_ac_schedule FOREIGN KEY (group_id,schedule_id,slot_key)
   REFERENCES activity_group_schedules(group_id,id,slot_key)
   ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT chk_ac_status CHECK (status IN (0,1,2)),
 CONSTRAINT chk_ac_time CHECK (ends_at>starts_at),
 CONSTRAINT chk_ac_identity CHECK (
   (is_exceptional=0 AND schedule_id IS NOT NULL AND slot_key IS NOT NULL
    AND occurrence_week IS NOT NULL)
   OR (is_exceptional=1 AND schedule_id IS NULL AND slot_key IS NULL
    AND occurrence_week IS NULL)
 ),
 CONSTRAINT chk_ac_week CHECK (occurrence_week IS NULL OR DAYOFWEEK(occurrence_week)=1)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE activity_class_trainers (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 class_id BIGINT UNSIGNED NOT NULL,
 employee_id BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NULL,
 updated_at TIMESTAMP NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_act_class_employee (class_id,employee_id),
 KEY ix_act_employee_class (employee_id,class_id),
 CONSTRAINT fk_act_class FOREIGN KEY (class_id)
   REFERENCES activity_classes(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_act_employee FOREIGN KEY (employee_id)
   REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

- Names use same tested catalogue collation candidate, not arbitrary application lowercase or Arabic normalization. Trim edges using catalogue input helper pattern. Re-run actual equality matrix (case, accents/vowel marks, canonical accents, tatweel and NBSP, trailing spaces, Arabic/English, disabled, same vs different activity); do not claim this DDL passed merely because catalogue did. Native literal LIKE semantics can differ from unique equality. Capacity API 1..4294967295 or null; IDs positive PHP_INT_MAX-bounded integer.
- FK with (group_id,schedule_id,slot_key) is intentional: no mismatched group/slot even if schedule ID is real. Extra referenced UNIQUE is justified for integrity. FKs RESTRICT; explicit disposable removal, not cascade. Verify nullable composite FK, MySQL CHECK determinism/FK compatibility, malformed times, NULL UNKNOWN pitfalls and exact schema before use. If MySQL rejects a candidate constraint, obtain reviewed equivalent; do not silently weaken integrity.
- slot_key = server-generated canonical lowercase UUIDv4, same key through versions; API validates exact ASCII UUID grammar on update; no second occurrence_key. Optional DB grammar CHECK only if supported and justified; binary equality and nonnull + owner checks required. Unique occurrence tuple has all nonnull for ordinary classes; multiple NULL identities only for exceptional future classes. F02 never writes exceptional/cancelled/completed through API. F04 adds real exception/history evidence then; F02 cannot certify future exception guards solely using synthetic state flags.
- Effective period overlap and recurring conflict cannot be fully enforced by a simple unique key; transaction + owner lock + authoritative checks. Existing contracts unique (employee_id,start_date) and no job schema change. Do not add old-table indexes without measured need and reviewed plan amendment.
- New models ActivityGroup, ActivityGroupTrainer, ActivityGroupSchedule, ActivityClass, ActivityClassTrainer; explicit relations and field maps, immutable dates, UTC instants and boolean casts. DayOfWeek int enum 0..6, ClassStatus 0/1/2; localized labels (not extra selector keys). Class trainers are assignments, not delivered work. No extra counters, money fields, version engine, soft deletes, actor snapshots or unused tables.

Expected post-feature inventory: 21 migration entries, 57 routes, 48 registered permissions, 20 Select providers, nine essentials unchanged. Actual inventory checked in CI; don't adjust unrelated scope assertions blindly.

## 3. Transport and resource contract (TP03)

Keep /api/v1 prefix exactly once. Existing RequireStatefulBrowser, auth:sanctum, RequireStaffSession, exact group capability and new readiness gate. Detail/write route target parameter group, canonical positive decimal [1-9][0-9]* bounded PHP_INT_MAX, permission before existence, current target rechecked inside write lock. GET never generates or mutates domain state. Controller delegates FormRequest → Action or Query → explicit Resource → ApiResponse.

| Route | Request | Action/query | Success |
|---|---|---|---|
| GET /activity-groups | ActivityGroupsIndexRequest | ActivityGroupsQuery.index | 200, data.items + data.pagination |
| GET /activity-groups/{group} | strict no query/body | ActivityGroupsQuery.detail | 200, detail |
| POST /activity-groups | CreateActivityGroupRequest | CreateActivityGroupAction | 201 data: [] |
| PUT /activity-groups/{group} | UpdateActivityGroupRequest | UpdateActivityGroupAction | 200 data: [] |
| DELETE /activity-groups/{group} | strict no query/body | DeleteActivityGroupAction | 200 data: [] |

JSON mutation object, no query/files/method spoofing or unknown keys at any nesting. Follow existing ActivityMutationRequest raw JSON parsing (malformed JSON 400, valid wrong shape/fields 422), typed validated fields only; bound body via existing infrastructure plus field counts before expensive DB work. Reject numeric strings/floats/bool where integers required; reject numeric 0/1 for JSON native booleans. Date exact YYYY-MM-DD, actual Gregorian, MySQL-supported canonical date; no year overflow in calendar arithmetic. Name valid UTF-8 trimmed nonblank <=255. Integer IDs unique, capacity omitted/null clears, endDate omitted/null clears; startDate required both; isActive default true create, required update. On create require activityId; on PUT reject any supplied activityId (including same value). Do not infer omitted trainers or schedules: full replacement arrays required, 1..10 distinct trainerIds, 1..50 schedule objects. Create schedule objects exactly dayOfWeek/startTime/endTime; update optionally slotKey for retained slot, new object omits key. Reject null/duplicate/unknown/foreign/stale slot keys; nonnumeric weekday 0..6; exact HH:mm 00:00..23:59, end>start, no midnight crossing. Within submitted same-day overlapping slots 422 with field path, persisted conflict 409. Optional effectiveFrom PUT canonical date; default max(today,startDate); date bound/started-day rule §5. No Idempotency-Key on ordinary group CRUD.

Example PUT (all synthetic):
```json
{
  "name":"مجموعة السباحة A",
  "capacity":15,
  "startDate":"2027-01-01",
  "endDate":null,
  "isActive":true,
  "effectiveFrom":"2027-02-01",
  "trainerIds":[5,8],
  "schedules":[
    {"slotKey":"d57ea6d6-463b-4d85-a37f-4475b8d25f87","dayOfWeek":6,"startTime":"17:00","endTime":"18:00"},
    {"dayOfWeek":2,"startTime":"18:00","endTime":"19:00"}
  ]
}
```
List/detail exact scalar fields: id, activity {id,name}, name, capacity, startDate, endDate, isActive. Detail adds trainers array {employeeId,name,effectiveFrom,effectiveTo}, schedules array {slotKey,dayOfWeek,startTime,endTime,effectiveFrom,effectiveTo}; return current and future configuration periods, including future planned boundaries, ordered effectiveFrom then employeeId or day/start/slotKey. For expired group return its final effective configuration applicable on endDate rather than misleading empty details (review candidate); no new history endpoint. Historic name display uses current retained parent/employee names, not snapshot. No pay, contract dates/status, account, phone, raw timestamps, computed counts, classes or authorization leakage. All arrays deterministic. GET success message empty; mutations localized nonempty. Pagination exact existing shape {total,currentPage,perPage,lastPage}; default 15, max100 clamp valid oversize before SQL, stable out-of-range empty result, lastPage>=1. No arbitrary include or relation expansion. 
- Query allowlist only filter[search], filter[activityId], filter[trainerId], filter[isActive], sort, page, perPage. Literal valid UTF-8 search <=255, escape !/%/_ and bind. Strict positive scalar decimal ID filters; isActive query string 0/1; sort id/-id/name/-name (default -id, name tie id ASC); reject list/comma arbitrary input for non-search. Use existing Spatie QueryBuilder with validated original scalar values and explicit callbacks. trainerId means membership applicable at some current or future operating date; expired-only membership is not a match, unless a separate historic view is later approved. For finite groups require effective interval intersection with operating interval; no duplicate result from joins (EXISTS). This is a membership filter, not availability guarantee.
- Read-only REPEATABLE READ snapshot for count/items/detail periods with explicit connection use; no relation N+1. Use eager activity projection or safe explicit join; indexed membership EXISTS. Bounded related row queries, no data truncation. Max pending configuration boundaries in §5 is a proposed guard to bound detail; if expired detail or pending-period policy needs UI changes review now. Stable list count/snapshot, avoid multiplying count on joins. Current authorization checks precede domain data reads.

## 4. Authorization, selectors, provisioning and rollout (TP04)

| Permission | alias_name (Arabic) | Manager | Reception |
|---|---|---|---|
| activities.groups.index | عرض مجموعات الأنشطة | Yes | Yes |
| activities.groups.show | عرض تفاصيل مجموعة النشاط | Yes | Yes |
| activities.groups.store | إنشاء مجموعة نشاط | Yes | No |
| activities.groups.update | تعديل مجموعة نشاط | Yes | No |
| activities.groups.delete | حذف مجموعة نشاط | Yes | No |

Independent grants. Add GROUP_CATALOGUE/GROUP_RECEPTION in ActivityPermissions, aggregate separately in Identity PermissionCatalogue, keep existing catalogue constants and historical provisions intact. No role-name authorization, direct user grants or auto-added F03/F04 keys. Existing nine essential last-manager capabilities unchanged. CurrentStaffMutation rechecks original admitted session/capability after common lock; stale waiting actor denied before target writes. Reads/selects enforce actual permissions before target/provider query; no requirement for general Employees list/detail/contract salary read to assign trainers.

| Select key | Owner | Authorization proposal | Data |
|---|---|---|---|
| groups | Activities | activities.groups.index | All retained groups incl disabled/expired; value id, label activity name + " - " + group name consistently (disambiguates names across activities). |
| activeGroups | Activities | activities.groups.index | Group and parent active, parent supports subscription, endDate null or >= local today; future-start allowed. Same label; not capacity/seat or date-availability promise. |
| trainers | Employees | any of activities.groups.index/store/update | Active CLASS_ATTENDANCE Employee, EXISTS retained contract with end_date null or >= today; future-only allowed. value id/label employee name. No job/user/pay type/contract fields. |

Order groups by group name, then activity name, then id; trainers by name,id; no row cap/pagination/extra query parameters. One-to-five distinct registry keys, all authorization before shared readiness and provider reads; unknown/duplicate/invalid 422, mixed unauthorized 403, 401 unauthenticated. Use actual provider registration in owning module and shared Group activation readiness callback; recheck date eligibility on save. Query all eligible options once per provider, EXISTS not N+1, preserve current select controller contract.

Proposed feature marker activities.groups.v1 in existing identity_feature_provisions. Add ActivitiesGroupsActivation with exact five migration records/schema signatures, prerequisite Employees and EmploymentContracts ready; reuse existing activation/provisioning conventions, no new schema. Readiness check before target/domain access, after authorization; fail closed on missing/inconsistent marker/schema. Explicit admin-controlled one-time provisioning command (candidate identity:provision-activity-groups), exact name follows existing commands after source inspection. Under same Manager mutex, lock required roles/definitions/grants and validate prior prerequisites/viability; add missing five Manager and two Reception default keys without altering any old grants, custom roles, aliases or direct-user invariants. Store marker in same DML transaction; marker makes reruns no-op, even if later revoked. Fresh install uses existing SeedIdentityCatalogueAction fresh path after previous prerequisite provisions; routine reseed existing installs adds missing definitions only, does not regrant. Preserve postcommit/rollback cache invalidation, unknown outcomes/no replay, timeout handling and controlled grant evidence. Validate exact catalog and last-manager paths; no production command authorized.

Dependency guards cannot be bypassed between schema and grant activation. For legacy Employee/Activity writes, use explicit validated schema readiness: no F02 migrations/tables -> preserve pre-F02 behavior; coherent fully created tables -> enforce real dependencies even if feature grants not provisioned; partial/inconsistent schema -> fail closed for affected dependency-changing writes, safe Arabic conflict/unavailable per standards. Do not swallow missing-table errors or use speculative fake tables; prove fresh/partial/migrated/activated transition. Feature API/providers require complete marker and real schema. After previous feature closure, reviewed deployment order = backup/restore readiness, approved additive schema, definition seeding, explicit grants, validation; separate release approval.

## 5. Calendar, effective periods and occurrence reconciliation (TP05–TP06)

Capture one reference instant after acquiring mutation locks, use configured app.business_timezone (Africa/Cairo), not request/browser offset. Convert to canonical local today once. Use date arithmetic (inclusive end, exclusive period) with exact calendar days and no month overflow; avoid fixed 24h seconds across DST. Local HH:mm minute precision, store UTC DATETIME for actual occurrence start/end. Resolve each local wall time by testing valid timezone transition offsets/round trip; require exactly one matching instant (zero = nonexistent, two = ambiguous), reject with clear 409 for valid template whose required occurrence falls in DST gap/fold. Convert both endpoints independently, require end>start in UTC. Test with controlled actual IANA transitions, not fixed offset or reliance on PHP default normalization. No local "24:00", no cross-day schedule.

### Effective dates and history

- Create requires parent active and subscription-enabled (candidate accepted to plan review). Existing group PUT permitted when parent/group disabled for protected operation; no parent reassignment. Start today/future <= today+12 calendar months (clamped), end nullable >= start; on update existing unchanged historical start allowed. Moving start requires group not yet operated (check expected elapsed slots and persisted history, not merely status flag) and no conflicting protected refs. Changing end must not invalidate elapsed/started facts; proposed new changed end today or later, unless unchanged historical end; no retroactive shortening. Deactivation is metadata, not mass cancel.
- Effective intervals [from,to), intersect with group operating dates [start,end+1); null infinity. Each configuration boundary has nonempty active trainers and weekly slots when operating. On create effective_from=start. On full PUT, compare existing version applicable at cutoff; preserve interval portion before cutoff, close changed/removed rows at cutoff, discard superseded unexecuted future rows only after proving no protected class reference and reconciling classes. Keep unchanged rows when equivalent; never close at same date creating zero-length period. Retain UUID for edited existing slot; new slot UUID only when omitted (a truly new recurrence). An existing slotKey must be applicable at effectiveFrom or part of visible superseded pending configuration being explicitly retained, not a resurrected expired/foreign row. Retain historical version rows with actual or expected past use.
- **Same-day history protection (new conservative proposal):** date-only effective periods cannot represent an intra-day split. If any expected ordinary occurrence in the old configuration on local today has already started (including one not materialized), reject a configuration-changing PUT effective today with GROUP_EFFECTIVE_DATE_CONFLICT, instruct next eligible date. No silent shift, no deletion/reinterpretation of earlier today. Metadata-only and identical configuration writes not subject to this restriction. If no expected occurrence today has started, allow today; still reject moving a future occurrence into a started/elapsed time. This preserves both generated and unmaterialized history without extra version engine or timestamp-effective columns.
- **Future planning bounds (new proposal):** explicit effectiveFrom cannot be before max(today, proposed start), after finite group end, or more than 12 calendar months from today. Permit max 12 distinct future change boundaries per group (not counting existing current boundary); full PUT supersedes unexecuted configuration from chosen date onward. If a later protected occurrence depends on a superseded version, reject. Return all current/pending rows rather than truncate; bound total pending configuration read at <=13*50 slots and <=13*10 trainers plus necessary final historical projection for expired group. Enforce bound before writes. No additional configuration screen or revision table. If user wants unlimited scheduling changes this candidate requires reconsideration/performance gate.
- No new optimistic lock column/token: row mutex ensures atomic consistency, full replacement semantics are last valid writer wins, stale/foreign/removed slot keys rejected. If business requires detecting all stale same-slot edits, obtain separate approval of a version field; do not claim locks alone detect stale UI input.

### Identity and ordinary generation algorithm

1. Build candidate complete configuration in memory from locked rows. Validate operating bounds, period invariants, eligibility and schedule conflicts. Determine horizon [max(today,start), min(max(today,start)+59,end or infinity)].
2. On initial create generate future/unstarted matching occurrences only (proposed cutoff: starts_at strictly > captured now; never fabricate earlier-today class for newly created group). If valid finite window has no remaining matching occurrence, accept zero generated rows, provided trainer base eligibility is valid. Do not mark any past date completed. On scheduling-relevant PUT reconcile all affected already-persisted future classes (including beyond normal horizon) plus missing upcoming horizon. No unbounded catch-up in F02. Metadata-only name/capacity/isActive or identical configuration need not extend horizon; preserve all occurrences and allow safe deactivation even if later coverage gap exists. Explicit independent repair/sync belongs to F03.
3. Enumerate local dates/slot versions; group operating and effective periods both must cover date. Compute recurrence week = Sunday local date at/before nominal date. Stable logical key (group_id,slot_key,occurrence_week); class ID and week never recomputed from an individually changed starts_at. New version same UUID, weekday/time change within same original recurrence week remains same identity. For a week split by effective date, first consider previous version's applicable occurrence before cutoff; if it already started or is independently protected, retain it and do not generate a second same-key occurrence. If an old still-future occurrence is before cutoff, preserve it; new version begins at next applicable recurrence week, not two occurrences for one slot. If old future occurrence at/after cutoff moves to a new nominal date before cutoff, no retroactive generation; reject if it would move to elapsed time, otherwise remove only disposable old occurrence when the new version has no applicable occurrence that week. New UUID genuinely new slot may add its own non-overlapping occurrence. Deterministic same-week matrix, including old Saturday → earlier weekday and old Tuesday → later weekday, date boundary Sunday and after inactivity, must be approved and tested.
4. Existing key: ordinary unstarted, unprotected, applicable change -> update allowed actual times and schedule version link in place, diff trainer IDs; preserve class id. Already elapsed/started, completed, cancelled, exceptional or independently altered -> never overwritten/resurrected; conflict when change requires modifying protected fact. Cancelled and exceptional states not writable in F02; real additional history/booking ownership guards arrive in F04 and later modules before those commands go live. If unchanged, no update. Missing key -> bulk insert only; never broad upsert overwrite or INSERT IGNORE. Removed template -> delete only future pristine unused key after deleting its disposable assignments explicitly; don't remove history merely because outside horizon. Reintroducing a truly new slot is a new recurrence, not resurrecting prior cancelled facts.
5. Validate final required class candidate dates for *every* configured trainer (no implicit exclusion), actual times/no collisions, including future config beyond ordinary horizon: validate at least first applicable occurrence for each new version/trainer/slot when not materialized yet (candidate); no requirement for endless contract. Query inserted identity tuples back using bounded sets/chunks in same transaction, map actual generated IDs by key (do not infer consecutive auto-increment IDs), bulk insert/diff assignments, verify counts. Preserve prior slot rows needed by class FKs; reconcile class references before removing superseded future versions. All-or-nothing.
6. **Synchronous technical limits for review:** 50 weekly slots, 10 trainers per configuration (approved); 60 local days; at most 1,000 distinct affected ordinary identity keys (existing + candidate union) and 20,000 combined old/new assignment row candidates per group mutation; bulk statements chunks <=500 rows, bounded queries. A single fixed schedule of 50/week yields at most 450 ordinary occurrences over 60 days; 4,500 links for 10 trainers (9 occurrences per weekly slot), multiple cutovers/old+new enlarge work. Count before write and reject GROUP_GENERATION_LIMIT with safe localized explanation if exceed; no partial commit, silent truncation or automatic background work. Validate actual upper-bound stress on guarded MySQL/shared-host-like limits; refine before release only with approval. F03 sync/catch-up and 12-month subscription coverage have separate bounds/plans, not limited to 60 days for real commitments.

## 6. Conflict and contract eligibility algorithms (TP07)

### Interval and recurring conflicts

Normalize time intervals as [start,end), date intervals [from,to) with finite/infinite endpoints, derive inclusive group end -> exclusive next local day safely. Two slots collide iff timeA.start<timeB.end AND timeB.start<timeA.end AND same weekday AND the intersection of applicable group/slot/trainer dates contains that weekday (compute first matching date at or after max(lower bounds); compare exclusive upper). Same-group non-overlap independent of trainers; cross-group per common assigned employee. Consider all retained future applicable schedules of other groups, including disabled group/activity with relevant commitments/configurations; do not filter only is_active. Skip candidate's own replaced versions, but test preserved earlier period/current actual classes. For a new version intersect after relevant effective cutoff and actual future date; check generated candidate UTC overlaps with retained current/future actual classes of group or trainer, using class start indexes/employee link indexes and precise half-open times. Include exceptional/rescheduled/substitution facts when actual F04 owner introduced; no fake bookings. Query scoped trainers/groups using indexed employee membership and grouped bounded loads; don't iterate calendar indefinitely or issue per-date queries. Reject actual same trainer conflicts even when different groups start beyond current materialization horizon. Tests include nonintersecting weekday in short date overlap, adjacency, finite endpoints, two trainers, prospective versions and disabled groups.

### Employee-owned eligibility

Add focused Employees TrainerEligibility service: given locked real employee IDs and required local dates, select only employee id, is_active, attendance_type and necessary contract start/end; no job or pay columns, no user requirement. Use actual unique (employee_id,start_date) index; query candidate contracts overlapping finite required interval in batches. Merge consecutive inclusive intervals for coverage calculation (not database changes). Match every required date; future-only allowed; past-only/no coverage rejected. Base selection requires active + CLASS_ATTENDANCE + at least one current/future contract even if no generated date. Contract facts not exposed through group payload or conflict response (safe trainer IDs/affected field only where authorized and approved; no private salary/terms). Future date gap visible 409; don't select replacement or silently omit. Never confuse assignment with actual delivery.

Add Activities TrainerAssignmentGuard (focused read/check service; no HR writes). Call within Employees existing transaction under shared Employee lock for status/class mode or contract date mutations; no recursive HTTP action/authorization on internal integrity check. Deactivation/type change rejects if future actual assignment or any remaining applicable future recurrence is present; preserve started/elapsed facts. Employee delete also reject *any* retained group or class trainer FK reference, even historic. For contract changes, compare coverage before/after across affected future assigned class dates and recurring date intervals where coverage would actually be lost. Check date differences of inclusive intervals against effective group/trainer/slot windows via weekday existence, not enumerate infinite days. Includes already materialized classes and previously covered future assigned recurring dates; no requirement to extend a finite term to infinite group, no new failure for a pre-existing natural future gap that the edit does not worsen. Same-day in-progress assignment protected against reducing its class-date coverage; no retroactive changes to prior attendance facts. Candidate policy: shortening previously open term may be blocked by unmaterialized future recurrences that were covered; resolve group assignment/end date first, rather than silently dropping trainer. Gap-free atomic replacement succeeds if final coverage unchanged; notes/pay-only or job-only succeeds. Explicitly review §12; this is broader than checking current 60-day rows and protects planned assignments without new workflow.
- Execute validation on resulting state of entire Employees operation (after tentative writes and before outer commit, or equivalent validated proposed final state); on failure throw BusinessException so predecessor/new contract, photo/linked account and other mutations roll back. Recheck snapshot of coverage under Employee lock for date-changing ops; avoid evaluating transient predecessor closure in isolation. Existing EmployeeMutationContext and ContractOverlapChecker scope remain; guard must not weaken account/contract permission/version/overlap checks or sensitive-query handling. New guards only run for relevant change/deletion with actual schema readiness; unrelated job/notes/pay writes do not acquire needless extra domain locks.
- No contract_id on class trainer: assignment date resolves current valid contract terms from Employees. Later Workforce/Payroll actual delivery and frozen approved payment snapshots have their own contracts. Do not add pay projections.

## 7. Transactions, lock order and deletion (TP08)

Existing protected writes use IdentityMutex manager row first (global write serialization already exists); do not introduce a parallel mutex. Shared sequence for Groups: own outer transaction (transactionLevel==1), manager mutex, current actor/access and initiating session via CurrentStaffMutation.lockPrepared, validated feature readiness, relevant parent Activity row, target Group row if present, sorted distinct old/new affected Employee rows (including previous scheduled trainer assignments) by id, scoped contract reads under those locks, effective trainer/schedule rows and class rows in stable primary-key order, assignment rows, revalidate, write and commit. Existing Employee mutations retain access/User/session, job rows, Employee rows and scoped contract locks; their new guard reads Activities facts under same manager + Employee lock. It must not acquire an earlier Activity/Group lock after Employee (read authoritative scoped data/current read while shared manager serializes); if locking reads on group/assignment records required for current state, explicitly document they occur only behind the same global mutex and prove no path holds domain rows before mutex. No new reverse lock path from groups into employee update or identity access. Existing Activity delete locks manager/session then Activity and checks actual group refs. Every cooperating writer that changes these facts must hold manager mutex before domain locks, including future F03/F04 or provisioning; also use Employee rows so trainer invariant has real per-employee serialization boundary.

Discovery of old trainer IDs from current target group while mutex held is not sole authority; lock all candidate Employee rows ascending, re-read memberships/versions/classes/coverage using current reads, fail on changed/missing state; no reliance on earlier consistent-read snapshot. Locking parent/group before employee is safe for cooperating code because global mutex precedes both; avoid forcing broad lock on all employees or entire class table for ordinary group operation. For cross-group conflict scoped queries, use current reads and locks only as required; exact actual SQL and indexes measured. No open outer transaction across network, UI, slow file or external service. Use existing 5s InnoDB session lock wait timeout, restore prior setting/disconnect on failure, transaction attempts=1 (no implicit replay), 1205/1213 and actual unavailable/unknown outcome follow existing 503 handling. Preserve request session retirement only after known rollback, no raw DB detail or assumed success. No Redis locks, advisory lock or new infrastructure. Unique constraints defend against direct DB violations; unsupported out-of-band writers not claimed safe.

Delete Group: lock parent/group and associated trainer Employee rows, actual class/assignment/template records. Reject if elapsed/started/completed/cancelled/exceptionally altered record, prior effective operational history (including expected elapsed slots even if never materialized), or other protected reference. Pristine future F02 class = scheduled ordinary, start strictly future, consistent identity/version and no independent mutation/commitment; once F04 introduces exception evidence or subscriptions real owner must extend guard, not assume status alone. Explicit delete disposable class trainers → classes → unused group trainers/slots → group. No cascading deletion, no deletion of employees/contracts/activity parent, and no blanket use of a future date to wipe historical config. Parent Activity delete blocked for any group. Status/mode update never mass-cancels groups/classes. Keep historical Employee refs and existing contract/link deletion guards. Test native FK restriction separately from Action behavior. Unknown FK errors remain safe unexpected errors, not generic business success. No direct data cleanup SQL on live DB.

## 8. File structure and ownership (TP09)

Candidate class paths following actual module style (no extra nesting/infrastructure unless justified):

- Modules/Activities/app/Actions/CreateActivityGroupAction.php, UpdateActivityGroupAction.php, DeleteActivityGroupAction.php; existing DeleteActivityAction updated.
- Modules/Activities/app/Services/ActivityMutation.php (minimal capability/readiness expansion), GroupConstraintErrors.php (or focused extension of existing ActivityConstraintErrors), ClassGenerationService.php, ScheduleConflictService.php, TrainerAssignmentGuard.php; one small recurrence/date helper in Support only if useful. Group action orchestrates locked domain calls, services do not open nested transaction.
- Modules/Activities/app/Models five models, Enums DayOfWeek/ClassStatus; Http/Controllers/ActivityGroupsController, Http/Requests/Create/Update/ActivityGroupsIndexRequest, shared group input validator, Http/Resources/ActivityGroupListResource and ActivityGroupResource, Queries/ActivityGroupsQuery, middleware, routes/api.php, service provider, ActivityPermissions, GroupsOptionsProvider. Explicit model projections/casts, no raw toArray or unrestricted fill.
- Modules/Employees/app/Services/TrainerEligibility.php, Services/Select/TrainerOptionsProvider.php, existing provider and existing six affected lifecycle actions/EmployeeMutation integration. Employee guard calls Activities read/check service; no duplicate contract store or dependency inversion abstraction just for one concrete boundary. Existing non-group functionality preserved.
- Modules/Identity existing registry/seed infrastructure + focused GroupsActivation/GroupsCatalogueGrants/action/command; use existing feature marker and cache conventions. Arabic module translations (exact current paths reviewed before edits), shared errors only where genuinely shared. No unrelated refactor or dependency.
- Tests in current tests/Feature, tests/Support etc using existing guarded native MySQL and browser harness, not new framework. Exact file/task mapping in tasks.md after plan approval.

## 9. Errors and localization (TP10)

Use existing BusinessException + ApiResponse + global handler, Arabic system translations, camelCase nested validation keys, safe diagnostics. Successful GET message "", no new HTTP-status enum requirement. Permission before target, malformed JSON 400, missing/expired auth 401, valid denied 403, missing authorized target 404, structural/range errors 422, valid state conflict 409, established unavailable/lock timeout 503, unexpected fault 500. No raw driver messages, HR data, credentials, stack or SQL in API. Candidate codes for plan:

| State | Code | HTTP |
|---|---|---:|
| Duplicate group name under same activity, including native known unique key race | GROUP_NAME_ALREADY_EXISTS | 409 |
| Parent lacks subscription support or inactive on create | ACTIVITY_NOT_SUBSCRIPTION_ENABLED / ACTIVITY_INACTIVE | 409 |
| Employee not active/class mode/no eligible retained contract | TRAINER_NOT_ELIGIBLE | 409 |
| Assigned date not covered by contract | TRAINER_CONTRACT_NOT_COVERED | 409 |
| Cross-group trainer time conflict | TRAINER_SCHEDULE_CONFLICT | 409 |
| Actual protected/persisted group time conflict | GROUP_SCHEDULE_CONFLICT | 409 |
| Effective date/current period/slot state conflict | GROUP_EFFECTIVE_DATE_CONFLICT | 409 |
| Valid recurrence ambiguous/nonexistent local time | GROUP_LOCAL_TIME_CONFLICT | 409 |
| Group/dependent history prevents delete/start/end change | GROUP_HAS_DEPENDENCIES | 409 |
| Employee/contract mutation would invalidate future trainer assignments | TRAINER_HAS_FUTURE_ASSIGNMENTS | 409 |
| Known activity or employee deletion in use | ACTIVITY_IN_USE / EMPLOYEE_IN_USE (preserve actual existing code if already defined) | 409 |
| Candidate bounded generation or pending-plan limit exceeded | GROUP_GENERATION_LIMIT / GROUP_SCHEDULE_LIMIT | 409 |
| Feature not ready/inconsistent activation | GROUPS_NOT_ACTIVATED (follow existing readiness error conventions) | 409/503 per established cause |

Map only exact known constraint names/driver state; do not classify all 1062/1451 as one error. Missing submitted parent/trainer ID handled as validation 422 on validated relationship fields; disappeared authoritative persisted reference conflict/404 as appropriate, test privacy. Same-request malformed overlap 422. Avoid logging expected 4xx routine; safe request-id technical failures, no raw pay or private record payload. Arabic aliases persisted according to shared permission rules.

## 10. Verification strategy (TP11)

All planned, **Not Run**. Existing guarded MySQL8/strict/UTC environment only, synthetic IDs/Arabic names/dates. Reuse current test-only HTTP OPcache/JIT disabled profile and native core self-tests; prior PHP SIGSEGV specific component unresolved, not production runtime fix. No test retries or ignored failure to achieve green. Do not substitute SQLite for real MySQL locks/DDL. Recheck exact branch/fixtures and permission inventory; preserve previous feature assertions, correct obsolete exact counts only for approved additions.

| AC | Verification |
|---|---|
| AC01–04 | Schema/model/forward migration tests; native authenticated HTTP create/read/update/delete, structural raw JSON and nested allowlists, limits, modes, date/start/end and same/different activity unique behavior with actual collation; no deferred routes. |
| AC05–06 | Employee eligibility matrix (any job, all pay types/no login, future/expired/gaps/consecutive contracts), exact interval weekday intersection unit cases, locked real cross-group conflict/adjacency/date windows beyond 60 days, disabled obligations. |
| AC07–09 | Pure clock/recurrence/DST boundary matrix plus MySQL generated rows and exact UUID/week identity, initial today/future/finite anchors, same-day boundary, midweek old/new before/after effective date, repeated identical updates, changed/added/removed slots and trainers, future bounds/rollback and actual historical preservation. Future F04 altered-state behavior remains a later real dependency gate. |
| AC10–11 | Action/API deletion pristine vs history, actual restrictive FKs, Employee mode/disable/delete and contract update/terminate/delete/replace both allowed and rejected, changed job/pay/notes allowed, explicit resolution then success. Existing account/photo/contract version tests retained. |
| AC12–13 | Independent native HTTP clients/connections with actual overlapping barriers for same trainer group/group, update vs generation, Employee disable/contract date mutation vs assignment, activity delete vs group create, group delete vs update in both orderings; expected global mutex contention plus Employee lock evidence; native unique/FK faults, bulk insert failure and postcondition rollback; actual timeout/deadlock/unknown outcome without automatic replay. |
| AC14–15 | All five independent capabilities/custom roles/Manager and Reception defaults, unauthorized target existence and stale actor before writes, provisioning idempotency/reseed/cache/partial state, selector mixed deny before reads, exact envelopes/scope/projections, readonly GET, filters/pagination, privacy. |
| AC16 | Guarded actual DDL candidate preflight, full MySQL SHOW CREATE and information_schema constraints/indexes/null behavior, raw violating writes, forward preservation on seeded prior schema, exact 21 migration inventory, no old-table changes; data-preserving migration review. |
| AC17 | Measured synthetic performance below; do not claim host SLA. |
| AC18 | Full existing + focused PHPUnit, Composer validate/platform/audit, Pint, native HTTP/CSRF/session and cached/uncached route scope, CI exact head and evidence; separate explicit merge approval. |

Performance matrix: progressive 20/100, 100/250, 200/500 activities/groups (D98), class volume 5k/25k/100k where fixture feasible, mixed recent/history/future, high-frequency schedule/employee skew, varying current/future/expired/disabled and pending periods, 1/10 trainers, 1/50 slots, upper-bound reconciliation and 500-row bulk chunks. Record actual generated counts, sample size, median and P95 only with sufficient samples (candidate at least 20 for read latency; smaller sample report median/max, not P95), wall time, query counts and growth, PHP peak/RSS, payload bytes, EXPLAIN and EXPLAIN ANALYZE of relevant read/conflict/index paths, lock acquisition/wait/hold and commit, native contention correctness and faults. Compare current global mutex cost to baseline; no speculative Redis/queue or extra index. Initial query regression targets: list at most 3 domain SELECTs (count + page + activity projection; empty 1), detail at most 4 (group/activity plus two projected period queries), one options query per provider plus existing readiness/authority overhead counted separately; write queries grow by bounded batches, not per class/date/trainer, except necessary row-diff operations. Any exceedance investigated, not hidden by relaxed assertions. No unmeasured milliseconds SLA; record actual safe bound throughput and host validation separately.

## 11. Delivery order and gates (TP12)

1. Plan discussion continued to the task-planning stage; preserve §12 choices and resolve any material ambiguity before implementation.
2. [tasks.md](tasks.md) authored with ordered small tasks, AC mappings and unchecked status; user review still required before implementation. Recheck branch source and resolve PR #27 documentation closure in order, reconcile shared handoff/Employees reference on #28, then explicit docs merge approval; one implementation branch from verified develop. Do not conflate green docs CI with new feature verification.
3. On approved implementation: guarded candidate DDL verification, exact schema/model/forward tests; readiness/provision/identity deltas; input/domain clock/effective/eligibility/conflict helpers; atomic generation and group Actions; actual cross-owner guards; routes/queries/resources/providers and Arabic localization; focused constraints/races/fault/security/HTTP regressions; measured performance and full CI; record tasks/AC evidence only when real checks passed. No task checked now.
4. Review exact verified head and diff, Ready for Review only after mandatory checks, explicit merge to develop; verify resulting tree. Production host compatibility, backups/restore and activation release separate. F03/F04 remain gated separate features.

## 12. Explicit plan-review decisions / limitations

The following are the concrete recommendations presented during plan review. The user requested continuation to tasks; carry them unchanged as the technical task basis. Do not infer approval of materially new business changes, an unverified DDL correction, changed limits, merge or implementation from that continuation. Any ambiguity/material contradiction discovered during verification must be resolved at the appropriate review gate.

| ID | Proposed choice to review |
|---|---|
| TP-R01 | Parent active + subscription support on create; existing disabled parent group edits permitted for protected operation. Finite valid group with zero matching future occurrences allowed. No retroactive new classes from today's elapsed slots. |
| TP-R02 | Minute precision, strict PUT activityId omission, 201 empty data, minimal list/detail projections; group selector labels activity - group, trainer current/future membership filter, activeGroups includes upcoming. |
| TP-R03 | Preserve date-only history: if any expected class today already started, today's schedule/trainer-changing PUT rejected with instruction to use next eligible date (metadata-only allowed). Changed end not backdated; explicit future effectiveFrom <=12 months; max 12 pending future boundaries. |
| TP-R04 | Same UUID slot/week identity, Sunday-start; effective midweek change preserves applicable prior occurrence and never duplicates; no past move, remove only unused future artifact. Full replacement last valid writer wins, no extra optimistic version column. |
| TP-R05 | Group metadata-only write does not generate or expand horizon; create and scheduling-relevant PUT generate/reconcile synchronously. Affected union <=1,000 ordinary keys/20,000 old+new assignment candidates; bulk batches <=500. Stress-test before release, no partial work. |
| TP-R06 | Contract changes reject lost coverage of materialized and previously covered future recurring assignments, including dates beyond current horizon; open-ended group need not have open-ended contract. Validate first applicable future config occurrence, not infinite future. No automatic exclusion/expiry action. |
| TP-R07 | Five candidate forward CREATEs and exact FK/check/index/collation design, same existing Manager mutex + Employee locks, no new schema on old tables; all real MySQL preflight and measured queries Not Run. |
| TP-R08 | Three selector permission mappings, marker/provisioning proposal, safe partial schema behavior, standard read and error mapping. Preserve existing capabilities/session/permission cache/grants and nine essentials; no F03/F04 permission registration. |
| TP-R09 | Test strategy and query-count guards, real native concurrency/fault/DST/scale evidence; no host SLA, no native PHP root-cause claim. |

No code/migrations, no tests for F02, no production operations, no new dependencies and no PR merge. Tasks are documented, not executed. Actual existing docs PR #27 must be explicitly resolved and reconciled before this doc PR merges.
