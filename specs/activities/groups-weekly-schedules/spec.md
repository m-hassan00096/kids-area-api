# Activities F02 — Groups & Weekly Schedules

> **Status:** User approved progressing from the specification to Technical Plan on 2026-12-02 (Africa/Cairo). BR01–BR12 and reviewed functional direction accepted, including the later correction removing job-title eligibility. See [plan.md](plan.md) and [tasks.md](tasks.md). User requested progression from plan to task preparation; the task checklist awaits review and all verification is outstanding. No implementation, merge or deployment authorized.
> **Baseline:** develop `c3488000c9d90c27ef4783d46998a3958274eb8e`, Employees F02 implementation merged (PR #26). [PR #27](https://github.com/m-hassan00096/kids-area-api/pull/27) closure docs open, exact head `9925992bb637f374f9048c177daec86edf74d69c`, [CI 46758320896](https://github.com/m-hassan00096/kids-area-api/actions/runs/46758320896) successful. Its merge and handoff reconciliation remain separate. No F02 tests run.
> **Sources:** [Activities](../../../docs/03-modules/activities.md) §§3–4, 9–14 and D06–D13/D68/D79–D85/D87–D89/D91–D94/D100; [Employees](../../../docs/03-modules/employees.md), [Architecture](../../../docs/01-architecture/backend-architecture.md), [Overview](../../../docs/00-overview/project-overview.md), [API](../../../docs/02-standards/api-standards.md), [DB](../../../docs/02-standards/database-standards.md), [Code](../../../docs/02-standards/code-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Localization](../../../docs/02-standards/localization-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md).
> **Owner:** Activities. Limited Employees eligibility/guard and Identity/Core integration. No new dependencies, multi-location, runtime workers or infrastructure.

## 1. Goal and boundaries

An authorized manager defines a subscription-supporting activity's operating group, capacity, trainers and weekly schedule in one create/update operation. The system validates real eligible trainers and non-overlapping schedules, persists the configuration and automatically generates its regular occurrences for the agreed horizon, atomically. Reception can read groups for operational use. Users need not create each class manually.

In scope: five protected CRUD group routes, five Activities business tables, effective periods and automatic generation/reconciliation on group writes; real trainer and activity dependency protection; three existing-registry Select providers; five permissions, localized validation/conflicts, tests. No structural alteration of existing jobs/employees/contract tables. No trainer entity or extra job flag.

Out of scope: separate class calendar/list/detail/materialization or synchronization routes (F03); cancellation/reschedule/substitution/exceptional create (F04); enrollment, capacity commitments, transfers/renewal, bookings/make-ups, actual child/trainer attendance, completion/payroll/financial transactions (owning later features); frontend implementation, audit subsystem, queues/scheduler/Redis/Cron, fake dependency tables or future permission registration. The current class model has future lifecycle values for stable compatibility; no endpoint to mark complete/cancel in this feature. Introduce real dependent protection when each owner exists, not fictitious tests.

## 2. Approved decisions

| Decision | Approved behavior |
|---|---|
| BR01 | F02 Groups & Weekly Schedules; F03 Class Calendar & Rolling Synchronization; F04 Class Exceptions & Schedule Adjustments. Independent reviewed feature gates. |
| BR02 | Active Employee with CLASS_ATTENDANCE = 2. Job title/ID/name is irrelevant (latest correction); no is_trainer, job filter or required account. |
| BR03 | Each assigned trainer must have an actual Employment Contract covering each class date. All three compensation types; dates inclusive in Employees. Gap-free consecutive contracts allowed; no endless contract required. |
| BR04 | Restrict invalidating Employee/contract writes until explicit assignment resolution; preserve history; no automatic replacement/cancellation. Job-only changes are not a training restriction. |
| BR05 | Effective-dated prospective trainer/weekly-slot changes, default today, retain earlier periods, protect elapsed/started/completed/cancelled/exceptional facts and real commitments. |
| BR06 | Hard delete only truly unused groups; remove only pristine, future, ordinary auto-generated scheduled artifacts without protected refs atomically; otherwise conflict, deactivation or valid end date. |
| BR07 | Initial 60 local calendar days from max(today,group start), inclusive, group-end cap. Fill/reconcile on relevant group writes. No GET writes. Future start bound 12 local calendar months. |
| BR08 | F03 explicit authorized bounded sync button from Groups screen; no independent sync screen/background service; conflicts visible, missing-only. |
| BR09 | Stable slot identity and original recurrence week; no duplicate, resurrection or overwriting individual exceptions. Cancellation/substitution/reschedule/exceptional-create deferred to F04. |
| BR10 | Separate exceptional creation permission; Manager default only, ordinary store insufficient. Lowercase canonical key activities.classes.store_exceptional; F04. |
| BR11 | activities.classes.synchronize; Manager and Reception defaults; F03 only. |
| BR12 | Sunday=0…Saturday=6, multiple non-overlapping slots/day and trainers, adjacent allowed; same-local-day end strictly after start; max 50 slots and 10 trainers per configuration as reviewed V1 technical bounds, not business limits; no arbitrary minimum duration/rest rule. |

The technical direction approved: five new tables, effective periods [from,to), logical stable unique (group_id,slot_key,occurrence_week), MySQL FK/UNIQUE/CHECK, shared Employee lock, transactions and bulk creation, targeted indexes, Arabic messages, standard response/pagination/selects. Final DDL, concrete lock order, precision of slot/week boundary reconciliation and measurements belong to plan; do not implement from a draft.

## 3. Business scenarios

### 3.1 Create and operate a group

- Each group has one real immutable activityId for an activity supporting subscription service; no new group-specific price, description or image. Name required, trimmed, max 255, unique within activity including disabled groups; identical names in different activities allowed. Confirm database equality behavior in plan.
- Capacity positive whole number or null (unlimited); no automatic enrollment or stored occupancy counter. Start date today or future through today + 12 calendar months (clamped calendar addition); optional inclusive end date >= start, or null continuous. isActive controls new admission, not historical operation/expiry. At least one distinct eligible trainer and one valid weekly slot required. Existing activity/group disable or disabling subscription mode never mass-cancels classes or deletes history; later confirmed obligations remain authoritative.
- Reject missing/invalid parent, duplicate trainer IDs, invalid fields, noneligible trainer, dates uncovered by any assigned employee's contracts, schedule collisions. All configured trainers are assigned to ordinary generated classes; do not silently drop a trainer whose coverage ends. If a finite group contains no occurrence in the 60-day window, the review proposal is to accept its otherwise valid configuration; no fabricated class. Confirm this and inactive activity create behavior in §11.
- Activity is immutable even if an authorized user edits a group. Start date can move only before operation and without conflicting refs; existing historical start date is allowed on update, not accepted as new backdated start. End date may be extended, removed or shortened only without invalidating protected history/commitments. Disabling preserves planned existing classes; no auto-cancellation or financial changes.
- Membership and schedule constraints apply even outside currently materialized 60 days to the effective dates when relevant group schedules coexist, not only active flags or a 60-day SQL scan. An overlap requires a real matching local weekday within the intersection of group operating dates, schedule and trainer effective periods and overlapping time ranges; adjacency valid. Consider actual rescheduled/exceptional future classes when later introduced. No false conflict for disjoint periods, or a date intersection without the relevant weekday.

### 3.2 Trainer selection and employment

An active employee with CLASS_ATTENDANCE may have an unrelated job title; the job is not an eligibility or authorization field. A retained current or future contract is sufficient for appearing in trainers Select, but every assigned date must be covered by an inclusive contract period. A future-only contract can cover a future group; expired-only/no contract cannot. Multiple consecutive contracts can cover different class dates; gaps on assigned dates conflict. Pay values are never read into group resources or used to determine eligibility. Do not equate an assignment with attendance/actual delivery or a payroll entitlement.

Employees must guard employee deactivate/delete, changing attendance mode, contract termination, future date edits/deletion, confirmed predecessor replacement and other writes that may reduce coverage, within the same shared lock used by generation. Evaluate the resulting effective contract state; allow notes/pay changes or gap-free replacement if all protected future class assignments remain eligible. No job-title guard. Explicitly remove/replace future group assignments via group edit before a conflicting employee/contract write; a group always retains at least one eligible trainer for required ordinary classes. If sole trainer, operator must resolve the affected configuration; no auto-assignment/cancellation. A later F04 individual exception is not needed to alter an ordinary future configuration. If a later independent class cannot be changed by F02, refuse the unsafe change until its owning operation can resolve it. Natural expiry is not a state write or automatic cancellation; initial writes/next generation validate coverage and report a clear conflict. Do not require an open-ended employment contract for an open-ended group.

### 3.3 Change effective configuration

- PUT changes ordinary group data and replaces the authorized prospective trainer and slot configuration using effectiveFrom. Default max(today, group start) for a not-yet-started group; otherwise today. Do not retroactively edit history. Existing unchanged startDate may be historical. Explicit effectiveFrom must be on/after local today and within applicable group period. Old effective intervals are half-open; do not introduce zero-length/overlapping versions.
- New slots get immutable server-generated slotKey; an existing slot retains it when changing weekday/time. Existing IDs in requests must belong to this group and valid editable configuration, no cross-group or stale references. Use a complete configuration, not one endpoint per trainer/slot. Identical replacement should be a no-op for logical identities/history except permitted metadata.
- Effective date selects applicable future classes; never rewrite elapsed/started classes (including earlier today), completed/cancelled or independently altered records. Preserve historical slot/trainer versions even if a past occurrence was not materialized. Ordinary future occurrences may be adjusted in place when their logical identity remains. Removal of pristine unprotected future occurrences only; protected removal fails. Future planned revisions are made visible by detail periods; exact replacement of later planned changes is proposed in §11. No silent lost exceptions or bookings.
- Group schedule and trainer assignment changes, class generation/reconciliation and guards are atomic. If one required occurrence/assignment is invalid, reject the entire group operation and retain its original state.

### 3.4 Delete or deactivate

A group with no protected refs can be deleted even if initial generation created disposable future artifacts. Delete only ordinary scheduled, never individually altered, strictly future/unstarted and otherwise unreferenced artifacts and their disposable assignments; delete eligible template rows and group explicitly in the same transaction. No unconditional cascade. Prior/started/completed/cancelled/altered classes, historical operational facts or real subscriptions/attendance/bookings/finance dependencies prevent deletion. Preserve all such data; deactivate or safely set an end date instead. Activities catalogue deletion must fail if any group references the activity; Employees deletion must fail when real trainer references exist. Existing activity status/mode changes must not cascade deletion or alter class history.

## 4. Date, recurrence and class generation contract

Business dates and recurring TIME are local Africa/Cairo (configured IANA timezone); instants stored UTC. Group and contract end dates inclusive; effective_to exclusive; no fixed offset or browser time authority. API dates YYYY-MM-DD; weekly input HH:mm local (minute precision proposed in §11); no overnight/24:00. Reject invalid, nonexistent or ambiguous local times for affected materializations rather than silently shifting them. Validate chronological UTC instants.

Window: inclusive anchor max(today,startDate), end min(anchor+59 days,group end if any). Generate only actual matching weekly weekdays within applicable periods. Relevant writes reconcile affected existing ordinary future occurrences and fill this horizon, including when the group starts later; do not arbitrarily extend it merely because an effective date is farther away. Use same calculation for repeated identical writes. A finite earlier end caps generation. Group creation cannot silently succeed if required generation fails. No background progress while system unused; F03 owns explicit catch-up, cannot fabricate completed classes/attendance. Later subscription coverage guarantees the entire confirmed agreement period even beyond 60 days, up to approved 12-month term; no F02 subscription writes.

Stable logical identity is (group_id, slot_key, occurrence_week), with original local Sunday-start week date. A generated class has generated BIGINT id; changing its permitted ordinary future time or day retains id for that recurrence slot/week. Individual reschedule (later) never changes the original week/slot identity. A midweek change after a logical slot already elapsed must not create a second same-slot/week occurrence; moving an unstarted occurrence into elapsed time is not a retroactive operation. Keep immutable cancelled and independently altered records; never resurrect or overwrite through reconciliation. Exact effective-boundary algorithm and uniqueness/NULL constraints need review and tests. F02 may delete only pristine future artifacts when their template is intentionally removed/shortened, not merely because generation is rerun. No same-slot duplicate on concurrent writes.

Class status scheduled=0, completed=1, cancelled=2; F02 creates only scheduled. Elapsed scheduled is not automatically completed. isExceptional false for F02; future exceptional classes lack ordinary recurrence identity and follow F04 rules. No actual attendance/pay.

## 5. Logical persistence (not migration authorization)

| Table | Logical fields / ownership |
|---|---|
| activity_groups | id, activity_id FK, name, capacity nullable positive, start_date, end_date nullable, is_active, timestamps |
| activity_group_trainers | id, group_id FK, employee_id FK, effective_from, effective_to nullable exclusive, timestamps |
| activity_group_schedules | id, group_id FK, immutable slot_key across versions, day_of_week, start_time, end_time, effective_from, effective_to nullable exclusive, timestamps |
| activity_classes | id, group_id FK, schedule_id FK where applicable, slot_key and occurrence_week ordinary identity, starts_at/ends_at UTC, status, is_exceptional, timestamps |
| activity_class_trainers | id, class_id FK, employee_id FK, timestamps; unique class/employee |

Use compatible unsigned BIGINT generated PK/FKs; RESTRICT default. Unique group activity/name, unique schedule group/slot/effective_from, regular occurrence group/slot/week, unique class/employee; CHECK capacity, dates, weekday, positive intervals, boolean/status and identity-type invariants. No duplicated occurrence_key plus competing composite identity; the earlier occurrence_key idea is represented by the composite tuple. Exceptional identity null behavior and exact FK consistency (including same-group schedule references) must be verified in MySQL. Group/slot versions and employee refs retained; no generic version/audit table, soft delete or trainer job flag. No class substitution history placeholders; F04 will add reviewed history needed then.

Candidate indexes: groups(activity_id,is_active); group_trainers(group_id,effective_from,effective_to) and (employee_id,effective_from,effective_to); schedules(group_id,day_of_week,effective_from); classes(group_id,starts_at), (starts_at,status); class_trainers(employee_id,class_id) plus true unique/FK indexes. Review actual query plans and redundant prefixes before finalizing. Existing contract owner queries use real indexes; no new index on old tables without measured need and plan review.

## 6. HTTP contract for review

All routes under /api/v1; module routes, current Sanctum/CSRF/effective role, FormRequests, explicit Resources, focused Actions, ApiResponse. No GET side effects; no extra group/trainer/slot mutation routes.

| Method | Path | Permission | Success |
|---|---|---|---|
| GET | /activity-groups | activities.groups.index | 200 standard paginated envelope |
| GET | /activity-groups/{id} | activities.groups.show | 200 detail |
| POST | /activity-groups | activities.groups.store | 201 localized message, data: [] (review proposal) |
| PUT | /activity-groups/{id} | activities.groups.update | 200 localized message, data: [] |
| DELETE | /activity-groups/{id} | activities.groups.delete | 200 localized message, data: [] |

Create example (synthetic):
```json
{
  "activityId": 1,
  "name": "مجموعة السباحة A",
  "capacity": 15,
  "startDate": "2027-01-01",
  "endDate": null,
  "isActive": true,
  "trainerIds": [5, 8],
  "schedules": [
    {"dayOfWeek": 6, "startTime": "16:00", "endTime": "17:00"},
    {"dayOfWeek": 2, "startTime": "18:00", "endTime": "19:00"}
  ]
}
```
PUT same mutable fields, omit immutable activityId (if accepted for compatibility it must equal stored ID; precise strict rejection proposal below), effectiveFrom optional, existing schedule objects include slotKey and new objects omit it. All submitted trainer IDs distinct, positive; arrays bounded; require whole integer day and capacity, native bool isActive. Omitted/null endDate or capacity means clear (full replacement); create isActive defaults true; update requires explicit isActive. Reject unknown/read-only fields, invalid nesting, duplicate slot identity, invalid date/time/type; no raw mass-assignment. Proposed PUT: reject any supplied activityId and instruct client to omit it.

GET index: Spatie Query Builder allowlisted filter[search] bounded literal group name, filter[activityId], filter[trainerId] (applicable retained membership from current/future configuration, proposed), filter[isActive]=0/1; sort id/name, default id DESC with stable tie-break; no arbitrary include/sort/filter. Standard page/perPage, default 15/max 100 clamp valid oversize. No N+1. Exact query grammar in plan.

Proposed minimal list Resource: id, activity {id,name}, name, capacity, startDate, endDate, isActive. Detail includes these plus trainers [{employeeId,name,effectiveFrom,effectiveTo}] and schedules [{slotKey,dayOfWeek,startTime,endTime,effectiveFrom,effectiveTo}], showing applicable current/future periods (bounded output/read plan; no separate history endpoint). Historical storage retained. No contract/pay/account/phone data, attendance or subscriber counts, raw timestamps, arbitrary expansions or unrelated detailed Employee/Activity data. GET message empty; Arabic successful writes; public keys camelCase, DB snake_case. Invalid fields 422, conflicts 409, authentication 401, authority 403, missing authorized target 404, safe unexpected 500/established transient outage 503 according to standards. No raw SQL/errors/personal data.

Candidate machine codes for plan: GROUP_NAME_ALREADY_EXISTS, ACTIVITY_NOT_SUBSCRIPTION_ENABLED, TRAINER_NOT_ELIGIBLE, TRAINER_CONTRACT_NOT_COVERED, TRAINER_SCHEDULE_CONFLICT, GROUP_SCHEDULE_CONFLICT, GROUP_HAS_DEPENDENCIES, TRAINER_HAS_FUTURE_ASSIGNMENTS. Submitted malformed time/within-payload overlap is 422; conflict with persisted state 409. Use existing shared error handler, not new response conventions or required HttpStatusCode enum.

## 7. Permission and Select contracts

Five new definitions only; exact stored Arabic aliases proposed: عرض مجموعات الأنشطة، تفاصيل مجموعة النشاط، إنشاء مجموعة نشاط، تعديل مجموعة نشاط، حذف مجموعة نشاط. Manager default all five; Reception index/show only. Custom roles independent; all actions validate current authority, no hardcoded role or super-admin bypass. Reviewed additive one-time provisioning for existing installations and fresh defaults; routine reseed never restores revoked grants or overwrites aliases/customized roles. Preserve nine existing essential last-manager capabilities, current activation prerequisites and stale authority/cache safeguards. Baseline 43 definitions/17 providers per Employees closure; expected F02 deltas +5/+3, exact aggregate rechecked before implementation. F03/F04 class permissions not registered now.

Existing GET /api/v1/selects?selects=groups,activeGroups,trainers; max five distinct keys; all eligible options, no arbitrary provider filters, silent cap/pagination or partial results. Unknown 422, unauthorized any key 403 before provider read, unauthenticated 401; each data element {label,options:[{value,label}]}. No dedicated dropdown routes.

| Key | Owner | Scope | Proposed permission |
|---|---|---|---|
| groups | Activities | all retained groups incl inactive/expired | activities.groups.index |
| activeGroups | Activities | group active, activity active and supports subscription, not expired (upcoming eligible for later future enrollment), not a seat guarantee | activities.groups.index |
| trainers | Employees | active CLASS_ATTENDANCE employees with current/future retained contract; all pay types, no job/login filter, only ID/name | any of activities.groups.index/store/update |

Stable name/ID order; exact same-name group label ambiguity and provider mappings in §11. Context-specific activity grouping uses paginated group index, not new Select parameters. Eligibility/concurrency checked at write, not trusted from select. Permission for an assignment lookup does not confer Employee detail, contract salary or other permissions.

## 8. Atomicity, constraints and security

Single outer transaction for create/update/delete, group/trainer/schedule/class writes and real owner guards; exception rolls back whole operation. Follow current shared manager/effective-authority transaction infrastructure and common deterministic lock order; employee rows serialize trainer conflicts against other groups and contract lifecycle writes, activity/group rows serialize parent/dependency/reconciliation races. Lock real rows before re-reading authoritative facts; use current/locking reads not stale snapshot. Review new/old employee IDs, order, prelock discovery and revalidation; must handle concurrent creation where no assignment row exists. No reliance on unlocked check-then-insert, naive overwrite upsert, Redis lock, or queue. Unique constraints defend independent generation and name races; bulk insert bounded batches for classes/assignments; safe retry semantics per current standards, no blind replay or hidden partial commit. Idempotent logical generation, not a new generic Idempotency-Key requirement on CRUD.

No access to real staff/children/payroll records for tests; synthetic guarded MySQL 8 strict UTC InnoDB. Preserve all existing migrations, runtime test profile, privacy, current permission/cache/session and last-manager protections; no production operations, schema alteration to jobs or new package.

## 9. Acceptance criteria (not executed)

| ID | Required acceptance evidence |
|---|---|
| F02-AC01 | Authorized group create with one/multiple eligible trainers, multiple slots and finite/unlimited capacity; five group routes and exact persisted/response fields, no deferred routes. |
| F02-AC02 | Reject invalid fields/unknown keys, empty/oversized arrays, duplicate trainer/slot identities, day bounds, overnight, zero/negative time/capacity, malformed dates; boundary adjacency accepted. |
| F02-AC03 | Group name unique within activity including disabled, same name other activity accepted; actual collation/race loser safe 409. |
| F02-AC04 | Real activity FK, subscription support, immutable activity, inclusive dates, local today/future bound and pre-operation start change rules. |
| F02-AC05 | Active CLASS_ATTENDANCE employee with any job, all pay types and no login eligible; inactive, wrong mode, expired/no/uncovered contracts rejected; future and consecutive covered contracts accepted, one uncovered assigned day blocks entire write; no salary exposure. |
| F02-AC06 | Same-group and cross-group overlapping applicable schedules rejected; disjoint effective dates/weekdays, adjacency and nonoverlapping times allowed. Trainer conflict beyond current generated window detected; disabled ongoing obligations respected. |
| F02-AC07 | Automatically generate exactly matching ordinary slots across inclusive 60 local dates anchored today/future start, cap finite end; correct UTC DST and day boundary behavior; no elapsed automatic completion. |
| F02-AC08 | Repeated writes and independent concurrent generation produce unique logical classes/assignments; same id across allowed future time/day changes, midweek elapsed identity never duplicated. |
| F02-AC09 | Prospective trainer/slot versions and future reconciliation retain historical/elapsed facts; changed, added, removed slots; earlier same-day started class unchanged; failure rolls back whole update; no overwrite of protected class facts (real F04 exceptions tested when introduced). |
| F02-AC10 | Delete pristine unused future-only group and artifacts atomically; reject elapsed/protected history and restrictive parent/employee refs; no historical cascade. |
| F02-AC11 | Employee deactivation or CLASS mode change and contract shortening/terminate/upcoming edit/delete invalidating future assignment rejected; allowed notes/pay/gap-free replacement and job-only update; remove/replace assignments explicitly then allow eligible change. |
| F02-AC12 | Real concurrent group/group same trainer, schedule edit/generation, employee stop/contract mutation vs assignment and activity/group delete/create in both lock orders; no invalid committed state, deadlock/rollback behavior observed. |
| F02-AC13 | Inject failure at class/trainer bulk write and owner dependency checks; no orphan/partial group/version/class/assignment, safe error. |
| F02-AC14 | All five independent permissions, default grants and one-time provisioning, no role bypass, revoked/inactive authority denied, mixed Select denied before reads, repeated routine seeds preserve grants/aliases, nine essentials unchanged. |
| F02-AC15 | GET read-only, exact list/detail/pagination/sort/filter and three authorized Select option sets, Arabic errors, no private HR/contract data, no N+1 or silent truncation. |
| F02-AC16 | Real constraints, restrictive FK, index/NULL/CHECK compatibility, forward migration and prior rows preserved; no old-table schema change, no job flag or extra tables. |
| F02-AC17 | Guarded synthetic 200 activities/500 groups and progressive class volume up to approved 100k illustrative target where feasible; EXPLAIN/ANALYZE, query count, response and generation duration, memory, lock wait/hold and concurrent correctness, record samples/limitations; no invented host SLA. |
| F02-AC18 | Existing relevant regressions, native authenticated HTTP/CSRF, full PHPUnit, Composer/audit, Pint, module/route scope/cache, mandatory CI; evidence at exact head and explicit PR merge gate. |

Future F03/F04 and enrollment/attendance/finance ACs are dependencies for later owners, not passed in F02. Exact test case mapping and thresholds are plan/tasks work; all criteria Not Run.

## 10. Delivery and verification

Specification discussion is accepted to proceed. The user requested continuation after the [technical plan](plan.md); review the [task checklist](tasks.md) before implementation, including the exact DDL preflight, current source/lock inventory, request/resource/provider contracts, race and performance strategy. No implementation or merge authorization inferred. Separate branch from develop and explicit PR merge. Existing Employees closure PR #27 must be handled in order; no merge inferred from successful CI. Preserve original PHP native SIGSEGV diagnostic limitation and guarded test-only runtime; do not claim production compatibility. No actual test/DDL/provisioning, live data, grants or deployment performed by this documentation.

## 11. Specification review refinements — technical plan gate

The user approved proceeding to the technical plan. The following reviewed recommendations are carried into that plan; exact choices and additional edge/technical limits are explicitly presented for plan review, not silently promoted into implemented behavior:
- Minimal create success data: [] as Catalogue; list/detail fields, strict PUT activityId omission, native bool isActive, 255-character name, minute precision, sort id/name and trainer filter current/future effective membership. If detail requires unbounded future period accumulation, choose a measured bounded representation rather than silent truncation.
- groups/activeGroups selector authorization, future-start inclusion, trainer lookup purpose, same-name label disambiguation (candidate activity name + group name if necessary); verify per-key role matrix.
- Full PUT supersedes pending unexecuted configuration from effectiveFrom onwards; preserve prior effective periods and refuse if protected later facts would be changed. User-visible detail must show pending periods before save. Exact same-day cutoffs, recurrence-week/day moves, stale slot keys and pristine artifact proof in plan.
- A valid finite group with no occurrence in the initial window is allowed (candidate); group create should require a subscription-enabled parent. Whether an inactive but subscription-enabled parent permits new group configuration is a separate candidate: recommend reject new group creation until the parent is active; existing groups remain editable for protected operation.
- For a future-effective edit beyond already generated/horizon dates, validate eligibility on affected actual generation/commitment dates and at least the first applicable occurrence of the new configuration (candidate), without materializing extra unbounded classes. Future synchronization may expose later contract gaps. Exact transaction/batch limits, DST rules, timezone testing, index/collation, lock acquisition, permission provisioning and API error mapping remain technical plan gates. No business/architecture expansion by assumption.
