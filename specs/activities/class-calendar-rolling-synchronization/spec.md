# Activities F03 — Class Calendar & Rolling Synchronization

> **Status:** F03-D01–D08 functional direction reviewed in conversation on 2026-12-06 (Africa/Cairo); user instructed us to continue independently. This written specification is submitted for review; concrete transport refinements below are proposals for that review. Technical plan/tasks, implementation and F03 execution evidence are Not Run. No merge or production authorization.
> **Verified baseline:** develop `4e9bed0746e7ab6fbbdce80e0af319d93df0497b`, F02 implementation merged [PR #29](https://github.com/m-hassan00096/kids-area-api/pull/29), reviewed head `009d0968753f35ae728e45731e78e0cbab4bb356`, identical reviewed/merged tree `d9871dfacd0e68666c33216ab0ce6031e0f8ca73`, [CI #300](https://github.com/m-hassan00096/kids-area-api/actions/runs/47448739635) 7/7; full 683 tests / 81,898 assertions, 40/40 F02 tasks and 18/18 F02 ACs closed in [verified closure](https://github.com/m-hassan00096/kids-area-api/pull/29#issuecomment-7437252421). Current registered inventory 21 migrations / 57 routes / 48 permissions / 20 Select keys / nine essentials. This is F02 evidence, not F03 tests.
> **Owner:** Activities; existing Employees eligibility/contract and Identity authority/provisioning boundaries. One location; Laravel 12, MySQL 8/InnoDB, shared hosting, Arabic-first.
> **Sources:** [Activities](../../../docs/03-modules/activities.md) §§3–4, 9–13, BR01–BR12, D80/D87/D94/D100; [F02 spec](../groups-weekly-schedules/spec.md), [F02 plan](../groups-weekly-schedules/plan.md), [F02 verified tasks](../groups-weekly-schedules/tasks.md); [Employees](../../../docs/03-modules/employees.md), [Architecture](../../../docs/01-architecture/backend-architecture.md), [API](../../../docs/02-standards/api-standards.md), [Code](../../../docs/02-standards/code-standards.md), [DB](../../../docs/02-standards/database-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Localization](../../../docs/02-standards/localization-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md).

## 1. Goal and scope

An authorized staff member opens a bounded class calendar/list, distinguishes persisted class facts from expected missing recurrence slots, opens an actual class detail, materializes one eligible ordinary occurrence when needed, or explicitly synchronizes one group from the Groups screen. F02 already generates/reconciles ordinary classes on group creation and scheduling-relevant updates; preserve that behavior. F03 fills missing future occurrences without rewriting existing class facts and without requiring a cron/worker. No automatic background progress. No separate synchronization screen or frontend implementation.

Use existing group operating dates, effective-dated weekly slots, trainers, Employee/Contract eligibility, and actual class assignments. Classes remain separate from recurring templates. Only F03 ordinary list/detail/store/synchronize capabilities are delivered. F04 owns exceptional create, reschedule, cancellation, substitution and related immutable history. Completion, attendance, subscriptions/renewal/transfer and their entire-agreement coverage, make-up, trainer delivery, payroll, invoicing and money are deferred to real owning features. Do not create placeholder records, flags, routes, dependencies or simulated owner integrations in application code.

## 2. Functional direction and decision traceability

| Decision | Direction |
|---|---|
| F03-D01 | One bounded expected/actual calendar/list, seven explicit filters (activityId, groupId, trainerId, status, dateFrom, dateTo, isMaterialized), standard pagination. Candidate maximum 31 inclusive local days; plan must measure projection/cardinality budget. |
| F03-D02 | Preserve ClassStatus scheduled=0, completed=1, cancelled=2. Expected row is not a persisted class: id=null, status=null, isMaterialized=false. No new database status. |
| F03-D03 | One explicit synchronization command per group from Groups screen; one atomic transaction; create only missing applicable future occurrences in the existing ordinary 60-day window. No whole-system unbounded sync. |
| F03-D04 | After inactivity, preserve actual history and allow read-only visibility of unmaterialized past expected dates where retained effective versions establish them. Ordinary F03 never backfills elapsed or started occurrences. No implicit completion, attendance or compensation. Historical facts requiring real correction belong to later owner review. |
| F03-D05 | Reuse stable ordinary identity (group_id, slot_key, occurrence_week) and class/employee uniqueness. Repeated and concurrent requests produce no duplicates, overwrite, deletion or resurrection. |
| F03-D06 | Four routes: GET list, GET persisted detail, POST ordinary single occurrence, POST group synchronization. Single create accepts groupId, slotKey, occurrenceWeek only; date/time/trainer authority is server-side. |
| F03-D07 | Four independent capabilities activities.classes.index/show/store/synchronize; Manager and Reception default grants, explicit additive one-time provisioning; no role bypass. |
| F03-D08 | Reuse F02 schema, services, enum and selectors. Target no new table/migration/package/Select key; any measured structural/index need returns for plan review. Expected 21/61/52/20/nine inventory. No redesign of shared lock boundary. |

D01–D08 follow the prior functional discussion. The exact range/filter syntax, sorting, projection merge, response counts and error distinctions below make the direction testable and are submitted for explicit specification review. Do not treat a proposed numeric performance limit or implementation detail as executed evidence.

## 3. Calendar semantics

### 3.1 Dates, recurrence and projection

- Use the configured business IANA timezone (Africa/Cairo default), local dates YYYY-MM-DD, authoritative server clock; actual startsAt/endsAt are UTC ISO 8601 instants. Convert the inclusive local date range into UTC bounds with correct DST handling, not a fixed offset or 24-hour multiplication. Reject malformed, reversed or oversized ranges before expensive domain queries. No implicit unbounded query.
- Actual rows are selected by their **actual local start date**, not original recurrence week or template's nominal date. Within the requested interval, show all authorized actual classes matching filters, including persisted past/future, disabled groups/activities, completed/cancelled classes, and actual exceptional rows if/when they exist. Past time alone does not change status.
- Expected rows are a read-only projection of retained effective schedules and trainer membership, within the group's operating period, with earliest applicable original-week slot identity exactly as F02. No new recurrence if another version already owns that original Sunday week, including a pre-cutover occurrence outside the requested range. Use enough version context to determine ownership; do not cut off the calculation at the display filter prematurely.
- Suppress an expected row whenever its ordinary identity already exists in persisted classes, **regardless of the actual row's date, status, trainer filter, pagination or presence in the current range**. A rescheduled ordinary row appears only at its actual time; an exceptional row has no ordinary identity and does not suppress a regular slot. Do not treat a cancelled row as missing. Never overwrite a stored assignment with the current template's trainer list.
- Missing historical expected rows are not evidence of actual delivery or guaranteed reconstruction of a former schedule: use only retained valid configuration; earlier deleted disposable pre-operation versions cannot be inferred. Label them unmaterialized, not cancelled/completed/absent. They cannot be created by either F03 write. Future expected projections outside the ordinary write horizon may be visible for planning but not materialized by F03; UI must not promise every displayed row is creatable.
- Project a nominal assignment as configured at that occurrence date. Eligibility is checked on creation, not claimed by a read; no hidden omission due to current inactive employee/contract. No salary, phone, account, employment contract or other HR details in response. Invalid persisted configuration or nonexistent/ambiguous applicable local slot time must fail safely and visibly (no shifted/fabricated time, silent truncation or concealed failure); precise safe mapping and bounded calculation in plan.
- GET performs no class, assignment, template, permission or other domain writes; existing session transport infrastructure is unchanged. Calendar listing uses one consistent read snapshot so an ordinary identity is neither duplicated nor lost because it materialized during the request. No Manager mutation lock for reads.

### 3.2 Filters and pagination (proposed precise contract)

GET /api/v1/activity-classes?filter[dateFrom]=2026-12-06&filter[dateTo]=2026-12-12&filter[groupId]=12&page=1&perPage=15

Both date filters required; inclusive maximum 31 local dates. No implicit default unbounded date range; frontend supplies selected calendar window. All other filters optional; combine by intersection. IDs positive integers in strict existing scalar query grammar; missing filter means all. No arbitrary include/search/filter/sort, arrays, repeated/unknown keys or body. Use existing transport validation and Spatie Query Builder allowlists for actual query predicates; projected filter logic must produce equivalent semantics, not paginate each source independently.

| Filter | Semantics |
|---|---|
| activityId | Current immutable parent relation of group, actual and expected. |
| groupId | Exact group, actual and expected. |
| trainerId | Actual persisted assignment for actual rows; effective nominal assignment on occurrence date for missing expected rows. No historical/current membership shortcut. |
| status | Integer 0/1/2, matches actual only; expected has null status. |
| dateFrom, dateTo | Both required, inclusive business local start-date window, max 31 dates. |
| isMaterialized | Query 0/1, 1 actual only, 0 missing expected only; omitted both. status with 0 yields empty intersection; not reinterpret expected as scheduled. |

Valid nonmatching filter IDs yield empty list, not protected target disclosure. No implicit active-only filter. Fixed deterministic chronological order startsAt ascending, then groupId ascending, then stable persisted ID or ordinary slotKey/occurrenceWeek tie-breaker (precise total order in plan); no arbitrary sort parameter initially. Merge/deduplicate before exact global total and pagination. Default perPage 15, valid higher clamp to 100; page positive, out-of-range returns empty items with correct total/currentPage/perPage/lastPage. Avoid overflowing page arithmetic.

Date cap is necessary but insufficient when many groups/slots/versions match. Plan must set and test a finite candidate-work and actual/projection merge budget, scoped SQL/index strategy and bounded memory before enumeration or materializing unbounded collections. Include both full-week lookaround and identity suppression in that budget. Reject oversized combined projection requests explicitly with safe 409 candidate CLASS_CALENDAR_LIMIT and advice to narrow date/activity/group/trainer filters; never silently omit candidates or invent totals. Actual-only reads use ordinary bounded indexed pagination rather than requiring the complete projection; no artificial 200-row selector cap. Exact budget, index need and implementation algorithm require plan review and actual measurements.

### 3.3 Public Resource proposal

Same minimal public class fields for actual list rows and persisted detail; no arbitrary nested includes or private columns. Actual class authority permits only minimal Activity/Group/Employee ID/name relation projections, not access to their full CRUD details. Trainers sorted employeeId ascending. Stable ordinary identity exposed, no database schedule-version ID, raw timestamps or pivot details. For exceptional actual rows slotKey and occurrenceWeek null; no exceptional create in F03.

Example **expected** row (illustrative UUID and synthetic IDs):
```json
{
  "id": null,
  "activity": {"id": 3, "name": "السباحة"},
  "group": {"id": 12, "name": "مجموعة A"},
  "trainers": [{"id": 7, "name": "مدرب A"}],
  "startsAt": "2026-12-06T14:00:00Z",
  "endsAt": "2026-12-06T15:00:00Z",
  "status": null,
  "isExceptional": false,
  "isMaterialized": false,
  "slotKey": "d57ea6d6-463b-4d85-a37f-4475b8d25f87",
  "occurrenceWeek": "2026-12-06"
}
```
For an actual ordinary row id is its positive integer, isMaterialized=true, status stored 0/1/2, starts/ends and trainer projection are actual stored facts. Date conversion in the consumer does not change original identity. GET detail accepts persisted positive numeric ID only; missing target 404 after permission/readiness, no synthetic detail ID. A projected row can be identified by group.id + slotKey + occurrenceWeek for POST.

Return exact standard envelope:
```json
{
  "success": true,
  "message": "",
  "data": {
    "items": [],
    "pagination": {"total": 0, "currentPage": 1, "perPage": 15, "lastPage": 1}
  }
}
```
GET detail data is the documented class object. No frontend or new dropdown API.

## 4. Ordinary materialization (single occurrence)

POST /api/v1/activity-classes (activities.classes.store).
```json
{
  "groupId": 12,
  "slotKey": "d57ea6d6-463b-4d85-a37f-4475b8d25f87",
  "occurrenceWeek": "2026-12-06"
}
```

Strict complete allowlist and canonical UUID/Sunday local week date/positive integer shape. Reject activityId, scheduleId, dates/times, status, trainers, isExceptional, arbitrary fields and aliases; no direct user-entered occurrence facts. Under the current authorized session, lock/re-read the group and relevant configuration. Resolve original-week identity and exact applicable nominal slot, trainers and UTC interval. Validate before any DML.

For a **missing** identity, require strictly future/unstarted nominal start inside the same group-specific inclusive F02 rolling window [max(today,startDate), min(anchor+59 days, endDate)] from captured server time, operating and effective periods, valid selected trainers and date-covering contracts, no same-group/cross-group applicable conflict or retained actual overlap. Do not require an active parent/group as a blanket admission rule: disabling activity/group/subscription support is not cancellation of continuing configuration/obligations; generation respects F02 semantics and creates only ordinary configured occurrences, never enrollment. Expired group or stale/foreign/removed slot not applicable; out-of-window or elapsed missing identity is 409 candidate CLASS_OCCURRENCE_UNAVAILABLE. Invalid field syntax is 422; missing group 404 after admission. No backdated creation, unlimited future extension or exceptional write.

If the exact ordinary identity already exists, return its existing ID (minimal authorized response) with no mutation, even if cancelled, rescheduled, now elapsed or outside current ordinary window. This is a safe idempotent acknowledgement of the existing record, not permission to fetch full detail without classes.show. Do not recompute or revalidate that existing record as a new occurrence, reset status, update timestamps/assignments, or create an alternative record. Existing ID lookup is by group + exact original slot/week; never identify a class by actual current time. An invalid/stale key with no existing record remains conflict. A racing group edit or deletion is resolved by the lock order, not stale client facts.

New insert 201; already present 200. Proposed minimal data on both:
```json
{"success":true,"message":"تم تسجيل الحصة بنجاح.","data":{"id":125,"created":true}}
```
Replay data created=false and existing ID, localized already-present message. This narrow exception to default data:[] is required to open the resulting class in the next authorized step. No generic idempotency-key table for this deterministic missing-only command; database uniqueness, current locks, no blind replay and explicit outcome verification suffice. Unknown commit is safe 503, not an invented successful response.

## 5. Explicit rolling synchronization and inactivity

POST /api/v1/activity-groups/{group}/synchronize (activities.classes.synchronize). Group ID identifies one group; no body/business parameters, no date override or all-groups bulk command. Same strict query/body allowlist conventions. Expose action from existing Groups screen; no separate screen/permission dependency on groups.update or classes.store. UI still needs appropriate read capability to access Groups screen. Other permissions do not implicitly grant synchronize.

1. Capture one server clock after acquiring appropriate current authority and domain locks; compute F02 ordinary horizon from group start/end and local today.
2. For applicable ordinary identities choose earliest nominal occurrence of each original week using retained version context. Strictly future only. Find existing identities irrespective of their actual starts/ends/status, preserve each unchanged; ignore exceptional identity for suppression. No destructive rebuild, updates, deletes, resurrections, duplicate links or silent replacement.
3. Validate every missing candidate's actual date-covering trainer eligibility and applicable group/trainer schedule/actual conflicts under existing serialized owner checks. An invalid missing candidate fails the **whole request** with safe conflict; do not silently skip it, generate only some trainers or report incomplete group as success. Already present facts are not requalified or altered. A zero-missing no-op returns success without trainer/class DML; this does not certify every stored historical or future fact is currently eligible for new assignments.
4. Insert only the missing ordinary class facts (status 0, isExceptional false) and all corresponding trainer links atomically, using real stable unique keys and actual inserted ID lookup. Retain existing F02 limits (50 slots/10 trainers, <=1,000 affected ordinary keys/20,000 combined assignment candidates and <=500-row bulk statements where applicable); exact missing-only work bound, scope of lock/load, and any stricter reviewed technical limit in plan. Ordinary 60-day window is at most 450 classes for one fixed 50-slot weekly configuration; effective version and history work requires its own measured bounds.
5. Return a truthful committed summary only after known commit. Expired group yields a successful zero-work response with null window; future group starts its horizon at future start. No scheduler/state transition at expiration. No work outside the group, no elapsed class backfill, no history changes even after months of inactivity. Subsequent synchronization fills the then-current future 60 days; missed past projections remain explicitly unmaterialized. Disabled ongoing groups remain eligible for necessary ordinary configured generation without reopening enrollment.

Proposed response 200 on success, including no-op:
```json
{
  "success": true,
  "message": "تمت مزامنة الحصص بنجاح.",
  "data": {
    "groupId": 12,
    "dateFrom": "2026-12-06",
    "dateTo": "2027-02-03",
    "expectedCount": 24,
    "existingCount": 18,
    "createdCount": 6
  }
}
```
Counts refer only to distinct applicable **strictly future nominal** ordinary identities within this window, including existing ones whose actual status/time differs. expectedCount = existingCount + createdCount on success. No skipped/failed pseudo-success counts, class ID array, or multi-group partial success. Expired/no window dateFrom/dateTo null, all counts zero. Valid nonempty window without future matches returns its bounds and zero counts. Retry after successful operation same fixed clock yields createdCount 0; later clock/new horizon can legitimately add new keys. Later confirmed 1–12 month subscription coverage beyond 60 days is still a separate owner integration; no subscription guarantee fabricated in F03.

## 6. API, permissions and activation

All paths under /api/v1. Current stateful Sanctum cookie/CSRF, live staff/session/role/capability checks, module registration, Form Requests, thin Controllers, focused Actions, explicit Resources, existing ApiResponse and shared exception/localization conventions. Permission admission before protected target or calendar data. Writes recheck actual authority/session inside existing outer transaction; fail closed on missing/incoherent F02/F03 readiness. No new role, essential permission or direct-user grant.

| Method | Path | Independent capability | Success |
|---|---|---|---|
| GET | /activity-classes | activities.classes.index | 200 |
| GET | /activity-classes/{class} | activities.classes.show | 200 |
| POST | /activity-classes | activities.classes.store | 201 created; 200 existing |
| POST | /activity-groups/{group}/synchronize | activities.classes.synchronize | 200 committed summary |

| Capability | Proposed Arabic alias | Manager default | Reception default |
|---|---|---|---|
| activities.classes.index | عرض قائمة حصص الأنشطة | Yes | Yes |
| activities.classes.show | عرض تفاصيل حصة النشاط | Yes | Yes |
| activities.classes.store | تسجيل حصة نشاط مجدولة | Yes | Yes |
| activities.classes.synchronize | مزامنة حصص مجموعة النشاط | Yes | Yes |

Reuse current module-owned permission aggregate and reviewed one-time provisioning marker infrastructure; exact feature key, command, prerequisite/readiness and cache semantics in plan. Fresh bootstrap includes only delivered defaults; explicit authorized additive provisioning for existing installations. Routine seeding does not restore revoked grants, rewrite customized aliases or grant future permissions. Preserve old group/employee features before and after F03 activation and nine essentials. Authorization uses permission, not role display string. Existing Select Registry keys activities/activeActivities/groups/activeGroups/trainers retain own eligibility/authorization and all-options contract; no new providers or duplicate endpoints, calendar history need not be limited by currently eligible trainer options.

Errors: validation 422, unauthenticated 401, denied 403, missing authorized persisted target 404, CSRF 419, valid input conflicting with actual state 409, known transient/unknown commit 503, unexpected safe 500. Reuse established trainer/overlap/date/generation/readiness codes where semantically correct; new candidate CLASS_OCCURRENCE_UNAVAILABLE / CLASS_CALENDAR_LIMIT exact alias/messages reviewed in plan. No raw SQL, pay, contract dates/terms or secret payload in logs/errors. No nested envelope, no GET mutation, no arbitrary bulk routes.

## 7. Data/architecture constraints and technical review gates

Existing F02 tables and real constraints (no DDL authorization): activity_groups, activity_group_schedules, activity_group_trainers, activity_classes, activity_class_trainers. Reuse ClassStatus, GroupCalendar, stable Sunday week, actual uq_ac_occurrence, uq_act_class_employee and restrictive FKs. Actual class indexes ix_ac_group_start, ix_ac_start_status, ix_act_employee_class and schedule/member indexes are baseline candidates to measure. No extra is_materialized column or projection table/cache, no new migration/package/Select provider expected. If measurements show new index or change to existing schema is needed, present evidence and obtain plan approval rather than silently edit old migrations.

Reviewed code reality: ClassGenerationService::candidates currently builds strictly future ordinary 60-day candidates (additional keys are affected already-materialized identities for F02, not general catch-up); ::nominal selects earliest applicable split-week slot; ::plan supports update/delete diffs for F02 and **must not be called naively to synchronize**. Plan a bounded reusable missing-only path sharing canonical date/identity/eligibility/conflict calculations and persistence, not parallel divergent business logic. GroupMutationContext currently loads all group configuration and affected employee IDs including historical references. Review long-history bounded read/lock work in F03 plan, no unsafe narrowing of cross-owner protection. Existing ActivityMutation explicitly allowlists catalogue/group writes and returns void; design minimal safe result-return/allowlist/readiness extension for F03, one outer transaction, live authority, current session and existing Manager/parent/group/sorted Employee/contract/config/class order. Reuse owner checks; no new global Activities mutex, no unapproved removal of existing Identity Manager mutex, no hidden deadlock/unknown-commit retry. Real independent MySQL race and rollback evidence mandatory.

Use current read-only repeatable-read snapshot pattern or reviewed equivalent, not per-row queries or GET generation. Explain actual combined projection strategy, identity suppression outside range and filter, bounded candidate calculation and total/paging; date/DST and immutable identity must use same owner rules as F02. Benchmark 20/100/5k, 100/250/25k, 200/500/100k activities/groups/classes with skew, high historical/pending versions, mixed actual/missing, wide/narrow windows and filters, zero/no-op/single/max group sync. Record actual EXPLAIN/ANALYZE, rows scanned, SQL count (domain vs authority/readiness), response/sample median/P95/max as supported, memory/RSS/payload, bulk work and lock wait/hold/commit. F02 #299 already saw ~1.5s Manager lock hold on max delete; do not declare production SLA or introduce unapproved architecture. Real hosting compatibility, provider daily backup/restore and mixed-user release checks remain separate.

## 8. Acceptance criteria — all Not Run

| ID | Testable acceptance |
|---|---|
| F03-AC01 | Four exact authorized routes, four independent capabilities and standard transport/resource contracts; no deferred writes or extra routes. |
| F03-AC02 | Calendar returns actual and missing expected rows with correct nullable IDs/status/flags/identity; persisted detail exact, unauthorized/missing targets safe; no GET domain DML. |
| F03-AC03 | Required date filters, max 31 inclusive dates, strict scalar input, filter intersection, actual vs nominal trainer and status/materialization semantics; correct global stable pagination/totals, no truncation/overflow. |
| F03-AC04 | Local date/UTC conversion including DST and day boundaries, inclusive group period, retained effective versions, original Sunday identity and split-week ownership; no false duplicate across cutover or range edges. |
| F03-AC05 | Actual row suppresses expected ordinary identity even outside display date/filter/page; cancelled/rescheduled/individually altered rows remain actual; exceptional rows do not suppress ordinary identity. Guarded synthetic protected facts only; real F04 owner commands deferred. |
| F03-AC06 | Historical expected rows clearly unmaterialized, expired/disabled/history preserved, elapsed scheduled not auto-completed, no fabricated attendance/pay or retroactive materialization. |
| F03-AC07 | Authorized ordinary single materialization accepts only valid group/slot/week, creates exact future applicable ordinary class and configured eligible trainer links; 201 ID result; rejects stale/foreign/malformed/elapsed/out-of-window/extra fields, no exceptional bypass. |
| F03-AC08 | Single replay returns same actual ID with created=false and no updates/duplicate links, including already cancelled/moved/elapsed rows; independent concurrent duplicate creates converge on one record. |
| F03-AC09 | One-group sync fills missing strictly future nominal identities across exact inclusive 60-day anchored/capped window; disabled ongoing config preserved, future and expired groups correct, no whole-system or arbitrary range command. |
| F03-AC10 | Exact committed summary counts and bounds, repeated no-op/rolling advance and months of inactivity; no backfill/updates/deletion/resurrection or partial skip. Preserve all existing classes, assignments and templates byte-for-byte except inserted rows. |
| F03-AC11 | All missing candidates require actual active CLASS_ATTENDANCE and gap-free covered contract dates; actual recurring/actual conflict and invalid local time reject atomically; existing facts/no-op not spuriously requalified. No pay/HR leak or hidden trainer omission. |
| F03-AC12 | Real concurrent single/sync/sync and group edits/delete, employee mode/deactivate/contract mutations; both lock orders, current authority/session and no invalid/duplicate committed state. |
| F03-AC13 | Native late class/link failures and known FK/unique, 1205/1213, uncertain commit outcomes preserve atomicity; localized safe failure, no blind replay. |
| F03-AC14 | Exact additive F03 provisioning/activation, fresh and existing installs; independent grants, revoked/inactive/session denied before reads, no role bypass or automatic regrant; F02 and nine essentials unaffected. |
| F03-AC15 | Bounded candidate/actual-only work, explicit range/work-limit error, no unbounded history scan/N+1/silent clipping; consistent read snapshot under concurrent writes, no private data or SQL exposed. |
| F03-AC16 | Actual guarded progressive scale/EXPLAIN/ANALYZE, query/response/memory/lock metrics, worst legitimate one-group sync, history skew and mixed projection; documented actual sample limits and no production SLA. |
| F03-AC17 | Existing F02 and affected module regressions, native CSRF/session/fault/race, exact migration/route/permission/provider/essential inventory, Composer/platform/audit/Pint/cache/scope, mandatory exact-head CI and explicit merge gate. |

## 9. Next review

Review this specification and its exact transport refinements; then prepare the technical plan separately (query/identity merge and count algorithm; history/boundedness; actual permissions/readiness/transaction/result paths; error mappings; precise test and benchmark gates). Review ordered tasks before implementation. No F03 code, schema, grants, tests, execution, merge or deployment authorized by this documentation. Reconcile F02 closure in the same documentation PR against verified Git history. No extra handoff file.
