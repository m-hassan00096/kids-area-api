# Activities F04 — Class Exceptions & Schedule Adjustments | Functional Specification

> **Status:** User approved F04 scope D01–D10, written spec R01–R07 and [Technical Plan](plan.md) TP-R01–R08 on 2026-12-09 (Africa/Cairo). [Execution checklist](tasks.md) submitted for explicit review (52 tasks, 0 verified); no implementation, migration execution, grant or production authorization. All 19 F04 ACs Not Run.
> **Verified baseline:** develop `30eb889a6f731897028e95168b39a302df280e8c`, F03 implementation [PR #31](https://github.com/m-hassan00096/kids-area-api/pull/31) merged at `540bcb4ce5d52a8db933d496b317d7d6f4253d9b`, exact [CI #335](https://github.com/m-hassan00096/kids-area-api/actions/runs/48280746833) 8/8; 845 tests / 152,515 assertions, Pint 544; identical merged tree. F03 documentation [PR #32](https://github.com/m-hassan00096/kids-area-api/pull/32) merged into current develop; exact [CI #336](https://github.com/m-hassan00096/kids-area-api/actions/runs/48299205055) 8/8, 845 tests / 150,649 assertions, Pint 544; identical reviewed/merged tree `3b73772b354184cf4292ba0cd6a44e2bb651ec0c`. F03 closed 42/42 tasks and 17/17 ACs. Current inventory 21 migrations / 61 routes / 52 permission definitions / 20 Select keys / nine essential capabilities. Prior CI is baseline evidence, not F04 verification.
> **Owner:** Activities. Existing Identity current authority/provisioning, Employees eligibility/contracts, shared API/time/privacy standards. One location; Laravel 12, MySQL 8/InnoDB, Arabic-first, shared hosting.
> **Sources:** [Activities](../../../docs/03-modules/activities.md) §§3–4, 6–7, 9–13, BR01–BR12, D81/D89/D94/D100; [F02 spec](../groups-weekly-schedules/spec.md), [F02 plan](../groups-weekly-schedules/plan.md), [F03 spec](../class-calendar-rolling-synchronization/spec.md), [F03 verified tasks](../class-calendar-rolling-synchronization/tasks.md), [Employees](../../../docs/03-modules/employees.md), [Architecture](../../../docs/01-architecture/backend-architecture.md), [API](../../../docs/02-standards/api-standards.md), [DB](../../../docs/02-standards/database-standards.md), [Code](../../../docs/02-standards/code-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Localization](../../../docs/02-standards/localization-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md).

## 1. Purpose and approved scope

An authorized staff member can explicitly add an exceptional future class, move a persisted future class, change its assigned trainer set, or cancel it with the correct compensation decision. These commands affect one actual class, never the weekly template or all other occurrences. Preserve actual and nominal facts, original recurrence identity, assignment and operational change history. F03 ordinary materialization and synchronization remain separate capabilities and are insertion-only. F02 group generation/reconciliation must protect independently maintained facts.

Excluded: creating an ordinary class using arbitrary times, mutating an expected projection without materialization, completion/reopening/correction of elapsed classes, recording child attendance or actual delivery, generating makeup entitlements/bookings, subscriptions, fees/invoice/ledger, payroll, new generic Audit subsystem, separate history search endpoint, frontend code, new Select key, new packages/background infrastructure. Do not invent owner integrations or placeholder schemas. No release or deployment.

## 2. Approved functional decisions (2026-12-09)

| Decision | Approved rule |
|---|---|
| F04-D01 | Creation and changes concern strictly future/unstarted classes only. Existing mutation target must be scheduled and not started; cancelled/completed/elapsed facts are not editable here. |
| F04-D02 | Cancellation is retained status, not deletion. F02/F03 cannot recreate, reset or overwrite the cancelled ordinary identity. |
| F04-D03 | Reschedule preserves class ID, owning group, ordinary/exceptional kind, original slot/week identity and schedule provenance. Only actual time changes. |
| F04-D04 | Substitute replaces the full class-specific distinct trainer set (1–10 eligible employees), not group membership or weekly configuration. |
| F04-D05 | Every actual manual change records reason, authenticated actor, time and before/after facts. History is immutable. |
| F04-D06 | Reject same-group or shared-trainer conflicts against actual and applicable expected schedules, including unmaterialized occurrences. Adjacent intervals are allowed; no broad group exclusion. |
| F04-D07 | An individually adjusted class is protected against automatic rewrite/delete, even if restored to its nominal time and trainer set later. |
| F04-D08 | Exceptional class lies within the operating dates, has its own actual interval and trainers and no weekly slot identity. It is not a second regular occurrence or fee. |
| F04-D09 | Retries cannot duplicate effects; concurrent operators cannot silently overwrite each other's changes. |
| F04-D10 | Persist the ordinary cancellation compensation decision, without creating an entitlement, attendance, refund or delivery/pay evidence before the relevant owners exist. |

Approved preliminary design: a dedicated Activities-owned `activity_class_changes` history relation for class, operation, actor, reason, before/after and timestamp; exact types, FK/actor retention, indexes, migrations, protection/command revision and retry persistence remain plan gates. The four command routes in §5 and four independent Manager-default capabilities (no Reception default) were approved as the functional direction.

## 3. State, calendar and owner rules

- ClassStatus stays scheduled=0, completed=1, cancelled=2. Expected calendar rows still have id=null/status=null and cannot be mutated by F04. No extra status for rescheduled/substituted/exceptional; those describe actual facts, not completion. No automatic elapsed transition or status reset.
- Server captures the business clock under the owning locks, rechecks original target and destination before effects; a request waiting across the start cutoff must fail without writes. Start strictly greater than server now. Group start/end inclusive local dates; no overnight intervals; positive duration; DST ambiguous/nonexistent local times rejected rather than normalized. Use configured IANA timezone, UTC actual storage and existing F03 UTC resource output. No fixed offset.
- Check target group and parent still exist, do not change group or activity through these commands. Disabled activity/group or disabled subscription mode does not erase or cancel continuing obligations. Apply approved R01/R02 for exceptional admission and future bounds.
- Only active real Employees with attendanceType=2 and date-covering employment contract are eligible for a new or changed assignment, regardless of job, login or pay type. Reschedule rechecks the whole retained assignment at destination date. Substitute checks the full proposed set on actual class date. Existing removed trainer's history is retained. Cancellation releases the scheduled delivery assignment from future actual-class conflict/eligibility consideration only according to approved owner rules; it does not remove group membership obligations or revive old contracts.
- Conflict comparisons use half-open UTC intervals and applicable local schedule/effective periods; no overlap within a group or across any shared trainer, including disabled groups with continuing obligations. Exclude only the locked target actual class from its own reschedule/substitute check, never all classes in the same group. Exclude only the corresponding exact nominal recurrence identity where necessary to avoid self-conflict, not every occurrence of its slot. Retain the approved conservative F02/F03 reservation policy (R03); no new reuse loophole. No hidden omission on conflict or budget overflow.
- Read listing remains bounded F03 (31 inclusive local dates, existing actual/mixed caps, filters, stable pagination and primary read-only snapshot). Actual rescheduled row appears by actual time, globally suppresses its original expected identity, including outside current filters/page. Cancelled row retains its identity; exceptional row has null slot/week and suppresses no ordinary identity. No additional read domain DML/locks. Approved stale-write token projection and history visibility R04/R05.

## 4. Functional scenarios

### 4.1 Exceptional creation

Select group, one local date and start/end time, 1–10 distinct eligible trainers and reason. Create one actual scheduled exceptional class with no schedule_id, slot_key or occurrence_week. Cannot pass ordinary identity, actor, arbitrary status or payment/attendance fields. Check all group/date/trainer/conflict rules under lock. Return one persisted class ID; replay acknowledges the same ID. Nothing changes in group templates or other classes. Two intentionally separate nonoverlapping exceptional operations may succeed; two conflicting operations cannot both commit. No ordinary slot can be duplicated using the exceptional endpoint.

### 4.2 Reschedule

Target a persisted scheduled strictly future class. Supply new local date/time and reason. Retain trainer set, class ID, group, status, kind, original identity and schedule provenance. A move across weeks does not shift occurrence_week or create another regular occurrence; validate destination dates, all retained trainers and conflicts. Preserve exact prior interval in immutable operational history. The original expected occurrence stays suppressed; future ordinary generation cannot restore the prior time. If the desired trainer must change, use the separately authorized substitute operation (not an implicit swap). The two operations are independently atomic, not a combined command.

### 4.3 Substitute

Replace the entire actual trainer ID set with the submitted distinct set (order irrelevant). At least one, max ten, no duplicate and no other fields. May add, remove or replace trainers without changing time, status, identity or template. Retain before/after trainer assignments and reasons; unchanged trainer associations should not be needlessly rewritten. Use real Employee reference protection for live and retained historical references as decided in plan, not payroll evidence. The removed trainer is not credited as delivering; no delivery or pay conclusion from any assignment.

### 4.4 Cancel

Target scheduled strictly future class; mandatory reason. Change status to cancelled, retain identity, times and historical trainer set. Ordinary class requires explicit compensation choice; do not treat cancelled class as absence or automatically payable delivery. Exceptional cancellation is not an ordinary compensable occurrence (R06 specifies payload behavior). Persist decision for later entitlement owner; no actual entitlement/booking/refund/pay writes. A new cancellation on a terminal record cannot change its reason/decision. Same-key committed replay follows R04. No restore/reopen/delete endpoint. A lost response must not lead to another cancellation history event.

### 4.5 Group and downstream interactions

- F02 group update/delete, schedule version disposal, Employee stop/delete/attendance type/contract lifecycle and F03 materialization/sync must respect new manual history and current actual assignment. Existing shared Manager/owner serialization, current authority and Employee lock protocol must cover all competing operations. Before changing a group, do not invalidate protected actual dates or discard referenced schedule provenance. If an automatic change would overwrite/delete a protected occurrence, reject the group mutation atomically with existing dependency conflict; nonconflicting unrelated group edits may continue. Equality to current nominal facts is not proof of pristine history. Do not silently drop protected references.
- Future owner integrations must verify subscription entitlement and confirmed booking eligibility, capacity, attendance/delivery and downstream payroll protections before those owner operations are released. Do not promise these are enforced today when the real owner tables/contracts are absent. F04 does not grant additional attendance/pay privileges or insert fake dependencies.
- Protect historical class/actor/trainer facts against deletion. Exact identity actor storage and former trainer references (including Employees without current assignment) must be reconciled with existing conditional deletion rules in plan. Do not silently add a broad User/Employee deletion prohibition or lose history.

## 5. API and authorization

All paths relative to /api/v1. Separate capability admission, no role-name bypass or implication; current staff account, active role, session and capability rechecked before expensive reads and inside owner transaction before replay/effect. Existing native Sanctum/CSRF, safe Arabic envelope and FormRequest/Action boundaries. No new public GET, generic PUT/PATCH/DELETE, status-toggle or batch command.

| Method | Path | Capability | Manager default | Reception default |
|---|---|---|---|---|
| POST | /activity-classes/exceptional | activities.classes.store_exceptional | Yes | No |
| POST | /activity-classes/{id}/reschedule | activities.classes.reschedule | Yes | No |
| POST | /activity-classes/{id}/substitute | activities.classes.substitute | Yes | No |
| POST | /activity-classes/{id}/cancel | activities.classes.cancel | Yes | No |

Existing four F03 capabilities/defaults unchanged. Provision only these four definitions and Manager default grants through existing additive one-time activation after verified prerequisites; no Reception auto-grant, direct grants, alias reset or grant resurrection; custom roles can be explicitly assigned capabilities. Nine essential capabilities unchanged. Expected inventory 65 routes / 56 definitions / 20 Select keys / nine essentials; migration count follows approved plan, not claimed here.

Approved functional transport direction (R04/R05/R06/R07; exact syntax and representation in technical plan): native JSON exact fields, strict scalar IDs and distinct integer trainerIds, no extra keys or coercion, date YYYY-MM-DD, time HH:mm, explicit reason string. Exceptional body example:
```json
{"groupId":3,"date":"2026-12-20","startTime":"16:00","endTime":"17:00","trainerIds":[7,12],"reason":"حصة إضافية"}
```
Reschedule example:
```json
{"date":"2026-12-21","startTime":"17:00","endTime":"18:00","expectedRevision":2,"reason":"تغيير الموعد"}
```
Substitute example:
```json
{"trainerIds":[7,15],"expectedRevision":3,"reason":"تغيير المدرب"}
```
Cancel example (ordinary):
```json
{"isCompensable":true,"expectedRevision":4,"reason":"إلغاء الحصة"}
```
Create success 201 with data {id}; other successes 200 with data []. Refresh authorized detail/list before the next change. Same-key replay returns documented equivalent success, no new effect. GET message empty; mutation message localized. No raw private state, HR data, salaries, contact details, contracts, arbitrary history payload or internal DB attributes.

Validation: malformed inputs/headers, invalid dates, duplicates, missing reason, prohibited fields -> 422; missing authorized persisted target -> 404; current state/date/conflict/eligibility/dependency/stale revision/key mismatch -> 409 using shared BusinessException and existing applicable codes; current permission/session/CSRF per existing 401/403/419 rules. Reuse group/trainer schedule conflict and group dependency/local-time codes; new candidate codes CLASS_STATE_CONFLICT, CLASS_REVISION_CONFLICT and IDEMPOTENCY_CONFLICT only when the feature contract needs them; exact mapping/Arabic messages in plan. Actual known temporary outage/uncertain commit -> safe 503; unexpected faults -> 500. Preserve X-Request-ID, do not log raw reasons, snapshots, keys, private bindings or SQL traces to clients. No unsafe automatic retry.

## 6. Approved functional refinements (R01–R07, 2026-12-09)

| Ref | Issue | Approved behavior |
|---|---|---|
| F04-R01 | Future date bounds | New exceptional or reschedule destination may be beyond F03's ordinary 60 days but within inclusive group dates and at most 12 local calendar months from server today, with leap-day clamp. Do not impose that new-destination cap on cancellation/substitution of an already persisted future target. Bound work per single operation; no unbounded occurrence generation. |
| F04-R02 | Disabled groups/activities | Allow explicit operational adjustments and exceptional creation in disabled but still operating groups only under the independent capability and all eligibility/conflict rules; no new enrollment, mode enablement or group extension. The user explicitly approved exceptional-on-disabled behavior, subject to these constraints. Expired/out-of-period dates rejected. |
| F04-R03 | Reuse of original time | Preserve F02/F03 conservative nominal reservations even for cancelled/moved occurrences and substituted-away nominal trainers. Exact target identity self-exclusion only; other applicable nominal schedules still block conflicts, including when their actual row moved/cancelled. This is intentionally conservative: cancellation releases the actual interval, but not a template reservation. Freeing the old nominal time requires an explicit cross-feature redesign and regression review, not an unnoticed change. |
| F04-R04 | Retry and stale edits | Require Idempotency-Key for all four commands, scoped actor + operation + group (create) or class (other commands). Same key/equivalent normalized request replays one committed outcome before stale/state check but after current authorization and activation. Same key/different input -> 409. Existing-target commands require expectedRevision, a server-owned optimistic token covering all relevant actual changes including F02 reconciliation (not second-resolution updated_at alone). Stale different-key request -> 409; lost-response retry must reuse original key. Persist outcome/history/effect atomically. Exact key grammar, revision representation, canonical fingerprint, retention and protected actor storage require plan review; no generic new platform. |
| F04-R05 | Read compatibility and history visibility | Add minimal opaque/integer revision to existing authorized class detail and actual list rows (null for expected rows), with no new permission or route; exact shape is a technical plan gate because F03 resource shape was exact. Keep full history backend-retained, not exposed by default to Reception through classes.show; no raw reason/actor/snapshots in ordinary calendar. Separate authorized history-read contract can be designed later if needed. |
| F04-R06 | Compensation field and no-op | Ordinary cancel requires explicit JSON boolean isCompensable; exceptional cancel requires omission or false (reject true). Required reason on all commands including exceptional create, trimmed nonblank, max 500 characters (Arabic/English preserved). Identical reschedule/substitute with current revision is a successful no-op (no change/history/revision bump, replay receipt still safe); new-key cancel on cancelled class conflicts. No undo command. |
| F04-R07 | Response and retention design | Exceptional 201 minimal id; other commands 200, data [] and refresh existing show/list before next action. Same-key replay returns equivalent original response; do not disclose current full details via write capability. Preserve immutable before/after class facts and relevant trainer identities in dedicated activity_class_changes; detailed actor FK/identity retention, history normalization, revision/receipt storage and safe migration design in plan, no automatic approval for additional tables or deletion semantics. |

R01–R07 were explicitly approved with the written specification on 2026-12-09. Technical plan review remains mandatory for exact schema, revision and receipt representation, retention, FK/delete semantics, bounded conflict strategy, staged schema compatibility and verification. Do not infer authorization to implement or merge.

## 7. Data and concurrency requirements for the technical plan

Existing actual tables already support exceptional nullable identity and statuses; current class trainer relation is a unique current class/Employee link, not replacement history. F02 pristine proof compares current nominal values and scheduled/future state; it lacks a persistent manual-history condition. Thus F04 needs real immutable history, explicit protection in all F02 affected paths (including start-date changes, discarded schedule references, deletion), exact proof that restoration to nominal values never makes a protected row disposable, and atomic before/after data. Do not rewrite applied migrations 20/21. Review additive forward migrations and populated upgrade, FK and unique constraints, schema readiness and one-time provision with fresh/upgraded/custom-role cases. No destructive migration/test reset beyond separately approved guard. No final table count before plan.

Reuse ActivityMutation/IdentityMutex and owner lock protocol, current authority/activation, parent/group/class and sorted relevant Employee locking, date coverage, exact scoped actual/recurring conflict checks. Account for old and new trainer sets and Employee/Contract races. Lock/re-read state and time before effect, no check-then-insert race, no blind upsert, one outer transaction for current facts + history + retry outcome. Plan must prove isolation, deadlock/timeout/unknown commit recovery and no partial effects. Reuse F03 bounded reads and measurements; do not simply call missing-only generator for exceptional candidates (that method requires a real nominal schedule). No new index/lock architecture change without evidence. Candidate benchmark scales 5k/25k/100k classes, relevant skewed retained histories and actual links, query shapes, EXPLAIN/ANALYZE where supported, native lock waits/holds/rollback, memory/RSS and bounded work; define exact limits in plan. No production SLA claim.

## 8. Acceptance criteria — all Not Run

| ID | Acceptance requirement |
|---|---|
| F04-AC01 | Exact four command routes, independent capability/role/session/CSRF and one-time additive activation; no privilege through F03 store, role name, Select or unregistered operation. |
| F04-AC02 | Strict documented request/response shapes, positive IDs, dates/times, reason, full distinct trainer set, disallowed fields and safe Arabic errors; authorized missing target 404, denied capability before target probing. |
| F04-AC03 | Exceptional create exactly one scheduled real class with null ordinary identity, valid operating dates, trainers and retained history; no weekly template, unrelated row or financial/attendance writes. |
| F04-AC04 | Existing target must be persisted scheduled and strictly future; reject cancelled/completed/elapsed/started or clock-crossing requests without mutation. No implicit completion or reopen. |
| F04-AC05 | Reschedule within/cross week preserves id/group/kind/original slot/week/schedule reference and trainer set; destination validated; history has old/new facts; no regenerated original. |
| F04-AC06 | Substitute complete new distinct 1–10 trainer set, actual-date coverage, preserved unchanged facts and before/after assignment history; no group template edits or inferred delivery. |
| F04-AC07 | Cancel retains row, identity/times/assignments and immutable reason/actor/time/compensation decision; terminal conflicts and replay correct; no attendance, entitlement, refund/pay effects. |
| F04-AC08 | Business clock, inclusive group dates, allowed future bound, adjacency/non-overlap and DST ambiguous/nonexistent instants; disabled/expired behavior follows approved refinement. |
| F04-AC09 | Same-group and cross-group trainer conflicts against actual and applicable nominal dates, including unmaterialized and disabled continuing configuration; exact self-exclusion, no broad bypass; preserve approved reservation behavior. |
| F04-AC10 | Eligibility independent of job/login/pay type; all required active date-covering CLASS employees, actual Employee and Contract conflicting lifecycle actions serialize correctly; removed trainer history survives. |
| F04-AC11 | Durable manual protection even after return to identical nominal times/trainers; F02 group edits, start/end changes, slot removal, version disposal and deletion reject incompatible rewrites, permit unrelated safe edits. |
| F04-AC12 | F03 actual/expected suppression, replay/sync and stable page/filter semantics remain correct after exceptional/reschedule/cancel/substitute; read-only primary snapshot, no extra domain DML/locks or private history leakage. |
| F04-AC13 | Same-key equivalent replay, changed payload conflict, concurrent duplicate, stale competing edit, no-op and terminal behavior per approved R04/R06; zero extra effects/history and current authority checked. |
| F04-AC14 | One outer atomic class/link/history/retry transaction, real unique/FK constraints, late failures/1205/1213/unknown commit and explicit recovery, zero partial state or unsafe automatic retry. |
| F04-AC15 | Real independent native HTTP/MySQL races with group edits/delete, F03 ordinary generation, same/different class/owner, Employee stop/contract termination and role/session revocation, exact retained facts. |
| F04-AC16 | Immutable minimal operational history and authorized response/privacy/logging; actor/old trainer retention and deletion guard per approved plan, no generic Audit or new unrelated read capability. |
| F04-AC17 | Additive populated forward upgrade and fresh prerequisites, safe schema readiness, one-time permission provision/replay/rollback/uncertainty/cache, customized roles and nine essentials preserved; no production grant. |
| F04-AC18 | Guarded bounded performance at approved scales including history skew, query growth/actual plans/lock hold/wait/memory/RSS, no silent truncation or unreviewed schema/architecture/limit change. |
| F04-AC19 | Exact approved inventory (65 routes, 56 definitions, 20 Select keys, nine essentials; migration count plan gate), prior F02/F03 and all affected owner regressions, Composer/Pint/MySQL/CI, explicit merge approval and actual merged-tree verification. |

## 9. Review gates

1. Written spec and R01–R07 explicitly approved on 2026-12-09; preserve D01–D10 and module reference.
2. Prepare/review technical plan with exact schema, read/write contracts, actor/retry/revision storage, protection and concurrency algorithm, error mapping, provisioning, guards, regression/performance evidence. Technical Plan and TP-R01–R08 explicitly approved on 2026-12-09.
3. Ordered [tasks.md](tasks.md) and all 19 AC mappings prepared for review; explicit checklist approval, final documentation PR mandatory CI and explicit merge approval before implementation branch.
4. Implement only approved feature; all 19 ACs remain Not Run until actual proof. No release authorization.
