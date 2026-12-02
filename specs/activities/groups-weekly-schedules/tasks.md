# Activities F02 — Groups & Weekly Schedules | Tasks

> **Status:** 14/40 tasks verified (T01–T14); 0/18 feature ACs verified. Exact permission head 7b44619 CI #283 completed 7/7 successfully. T15 shared coordinator and guarded native HTTP tests authored, exact new-head CI pending. Full actual domain locks and Actions remain later tasks. No production or feature merge authorization.
> **Sources:** [spec.md](spec.md), [plan.md](plan.md) (TP01–TP12 and TP-R01–R09), [Activities](../../../docs/03-modules/activities.md), [Employees](../../../docs/03-modules/employees.md), [AI Workflow](../../../docs/02-standards/ai-workflow-rules.md), other standards linked from plan.
> **Verified baseline:** develop `fa9c304b5169984828dde8b9a07f9394ff86b81c`; [PR #27](https://github.com/m-hassan00096/kids-area-api/pull/27) merged from `9925992bb637f374f9048c177daec86edf74d69c`, [CI 46758320896](https://github.com/m-hassan00096/kids-area-api/actions/runs/46758320896) 6/6 successful, identical tree `c9c0fb6e9c5e5dba01cdc019cdd9ce90a0ffac4b`. PR #28 reconciled from prior head `171a8db66ea1b1a4f9de4f8b91f78cecfb9f6158`; initial spec-head CI 46875596536 passed; prior task-head CI 46881079725 in progress at inspection. New exact-head CI pending. These are baseline/docs checks only.

## Execution rules

- One feature implementation branch `feature/groups-weekly-schedules` (candidate slug) from verified develop **after explicit documentation merge and separate implementation authorization**. Keep one implementation PR, incremental reviewable commits, no direct main/develop code writes. Do not merge either docs or implementation PR without explicit user approval. Existing PR #27 must be closed in order, with actual merge-tree verification; reconcile shared Employees/handoff docs on PR #28 without discarding either change.
- Each checkbox requires actual applicable verification, not merely authoring code/tests or queuing CI. Record exact head, commands/environment, Passed/Failed/Not Run, observations, failures and blockers. Do not count deferred F03/F04/Subscriptions/Workforce/Payroll/Finance scenarios as passed. Do not create dummy dependency records/tables or public routes for future features.
- Use only disposable guarded MySQL8/InnoDB strict UTC synthetic fixtures, established native HTTP harness and existing test-only no-OPcache/JIT profile. Prior native PHP SIGSEGV component unresolved; preserve all required checks, private diagnostics and no automatic request replay/ignored test failures. No production migrations, real data, grants, hosting changes or deployment.
- Preserve Laravel12 modular architecture, existing protected write boundary, existing nine essential last-manager capabilities, current Select Registry five-key/all-options contract, old table structures, old migrations and dependencies. No job-title eligibility flag, standalone trainer table, cron, Redis, Jobs, Scheduler or extra abstraction infrastructure.
- Apply reviewed functional/technical scope only; if real MySQL preflight exposes incompatible DDL, source differs, or an unresolved business edge/limit materially changes behavior, stop the affected task and record/review the resolution. No unapproved weakening of constraints, arbitrary new indexes, new permissions, extra schema or test thresholds.

## Phase A — Documentation and execution gates (5 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [x] T01 | — | Complete user review of module references, spec, plan and this checklist; confirm TP-R01–R09 as applicable, including conservative same-day effective cutoff, pending-boundary/row limits, full replacement and trainer coverage rules. Correct actual contradictions in owning docs before implementation. Verify exact docs-only changed-file list. |
| [x] T02 | T01 | Recheck PR #27 live status/head and required CI; obtain explicit closure merge approval, merge only to develop, verify resulting Git tree and preserve Employees F02 closure evidence. If already explicitly merged in a separate turn, verify rather than merge again. |
| [x] T03 | T02 | Reconcile PR #28 against updated develop, especially single handoff and Employees reference, preserving both independent changes. Confirm documentation-only diff, required CI at exact resulting head and review; obtain explicit docs merge approval and verify merged tree. No feature code in this PR. |
| [x] T04 | T03 | Obtain separate implementation authorization. Verify exact develop SHA, create one approved feature branch, open Draft PR after first coherent implementation/test commit; no merge or production action. |
| [x] T05 | T04 | Inventory actual source/migrations/route registry/permission keys/providers/provision markers, Laravel/PHP/MySQL/package compatibility and guarded fixtures. Verify baseline 16/52/43/17/nine essentials (or report actual differences). Reuse prior green baseline and rerun relevant mandatory checks where required; record exact commands/results. Read relevant canonical standards and actual owner Actions before edits. |

## Phase B — Schema and domain models (5 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [x] T06 | T05 | Guarded actual DDL preflight of all five candidate CREATEs from plan §2, including MySQL version, strict mode/UTC/InnoDB, FK type/collation, composite group/schedule/slot FK and CHECK compatibility, ordinary vs exceptional NULL identity, Sunday week, negative dates/times/integers. Verify catalogue-name equality matrix (case, Arabic accents/tatweel, NBSP, disabled, activity scope). If incompatible, propose equivalent reviewed correction before proceeding. |
| [x] T07 | T06 | Add five one-CREATE forward migrations in dependency order (groups, group trainers, group schedules, classes, class trainers). Verify actual names 000017–000021 or next unused sequence. Exact reviewed named constraints/indexes, no grant/data writes, no old-schema alterations, no destructive down. |
| [x] T08 | T07 | Add five Activities models with explicit field maps/casts/relations; DayOfWeek=0..6 and ClassStatus=0..2 integer enums and Arabic labels. UUID slot identity, UTC instants, exclusive assignment periods; no salary/delivery counters, job flag, audit tables or deferred command routes. Focused unit/model tests. |
| [x] T09 | T07,T08 | Native schema tests via SHOW CREATE/information_schema, direct negative writes for uniqueness, NULL, booleans/capacity, interval/time, group/slot and employee FKs; same-name different activity succeeds. Verify stable ordinary identity and direct deletion restriction. Only synthetic test data. |
| [x] T10 | T09 | Forward migration on populated guarded pre-feature fixture: preserve previous tables, rows, grants, markers and session/employee/contract data; repeat migrate no-op; exact added inventory five migrations. Record actual MySQL evidence and no old-table changes. |

## Phase C — Permissions, activation and integrity boundary (5 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [x] T11 | T10 | Add exactly five module-owned groups permission definitions with reviewed Arabic aliases to central PermissionCatalogue; preserve catalogue keys and existing nine essentials. Validate 48 expected total definitions; no F03/F04 keys registered. |
| [x] T12 | T11 | Add Groups activation/readiness using existing identity_feature_provisions and exact five schema/migration signatures; require Employees/EmploymentContracts prerequisites; authorize before feature read. Define separate dependency guard readiness for absent/coherent/partial schema, ensuring migrated-but-not-granted relations still protected. |
| [x] T13 | T12 | Implement Identity-owned additive one-time grant provisioning and command; fresh seed ordering, Manager five/Reception two defaults, existing installation explicit provisioning, preserve custom/revoked grants and aliases, atomic marker and cache/timeout/unknown outcome handling. No direct role bypass or regrant on repeat. |
| [x] T14 | T13 | Real provisioning/activation tests: fresh/upgrade, missing prerequisites, partial/inconsistent tables, marker/no-marker, rollback, repeat/reseed, custom and revoked grants/cache, existing nine-essential viability. Record exact tested fixture and counts. |
| [ ] T15 | T12,T14 | Extend existing ActivityMutation capability admission and transaction boundary, retain IdentityMutex/current actor/session checks, 5s lock timeout, single attempt, safe outcome and restore/disconnect semantics. Use common deterministic group/employee/contract/class order and current reads. Verify actual source path and no nested transaction/second mutex. |

## Phase D — Request and scheduling primitives (5 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [ ] T16 | T08,T15 | Strict Create/Update/Index FormRequests and typed group input: canonical raw JSON, unknown/nested fields, strict types, names/IDs/capacity, 1..10 trainers/1..50 slots, UUID keys, minute precision, dates, immutable activityId on PUT, full arrays, filters/sort/pagination, no query/files/method spoofing. Unit tests malformed vs valid input and Arabic camelCase errors. |
| [ ] T17 | T16 | Business clock/time helper capturing one reference instant after locks, configured IANA timezone, calendar addition without overflow, inclusive 60 dates and group/contract ends, exclusive assignment periods. Resolve DST ambiguous/nonexistent endpoints by exact round-trip, UTC instants, reject elapsed moves/overnight. Pure tests actual timezone transitions and boundary cases. |
| [ ] T18 | T17 | Effective configuration/version reconciliation helper: stable slot UUID, preserve historical versions, applicable weekday interval intersection, pending cutovers, conservative same-day protection and bounds; exact same-week previous-version handling and last valid writer semantics. Test midweek moves, repeated/no-op inputs, stale/foreign keys, no zero-length/overlapping effective intervals. |
| [ ] T19 | T17,T18 | Employees-owned TrainerEligibility service with active + CLASS_ATTENDANCE and real contract date coverage (all pay types, any job, no account requirement). Batch required dates/coverage intervals and current reads under shared Employee lock; no pay or private data projection. Test no/expired/future/gap/consecutive contracts and zero-occurrence base eligibility. |
| [ ] T20 | T18,T19 | ScheduleConflictService: same-group and shared-trainer recurring overlaps by actual matching weekday in intersecting effective/operating periods, UTC actual occurrence conflicts, adjacency, disabled obligations, dates beyond horizon. Use indexed batch queries, no infinite recurrence enumeration or per-day SQL. Focused unit and real DB tests including short intersections and future groups. |

## Phase E — Generation, actions and owner guards (7 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [ ] T21 | T15,T17–T20 | Implement ClassGenerationService candidate set and reconciliation under owner locks: group/slot/original Sunday-week key, applicable periods, 60-day initial window, future-start/end cap, no retroactive create or automatic completion. Missing-only insert; unchanged key no-op; allowed future time/day changes keep class id. |
| [ ] T22 | T21 | Persist bounded generation and trainer assignment diffs with <=500-row batches, reselect real IDs by unique tuples (no assumed auto-increment sequence), verify expected counts. Enforce candidate affected union <=1,000 keys and <=20,000 old/new assignment candidates before writes; no partial commits/upsert overwrite/INSERT IGNORE. Native DB focused tests for repeated execution and failed bulk operation. |
| [ ] T23 | T22 | CreateActivityGroupAction under shared mutation boundary: locked parent active/subscription-enabled, scoped name uniqueness, eligibility/conflicts and real contract dates, full config, atomic initial generation; zero future occurrence candidate allowed only under reviewed rules. Focused Action tests for valid/multi-trainer and rejection/rollback. |
| [ ] T24 | T23 | UpdateActivityGroupAction: immutable parent, guarded start/end, metadata-only/no-op vs scheduling change, effective dates/pending replacements, reconcile affected existing future and ordinary horizon, preserve past/config/class identity, remove only pristine unused future artifacts. No independent exceptions or retrospective edits. Test update matrix, bounded limits and rollback. |
| [ ] T25 | T24 | DeleteActivityGroupAction: locked actual dependency/pristine proof, reject elapsed/started/modified/history/protected refs; explicit disposable child deletion order before group, preserve real FKs, no cascade. Test pristine future deletion and protected cases/rollback. |
| [ ] T26 | T25 | Extend existing Activities DeleteActivityAction guard for real group dependencies, known FK mapping and current lock. Keep catalogue update/status/billing mode behavior without mass cancellation; tests for delete conflict, unused delete and preserved group/class data. |
| [ ] T27 | T24,T25,T26 | Add Activities TrainerAssignmentGuard integrated into EmployeeMutation and affected Employee/contract Actions: protect real group/class refs, deactivation/CLASS mode change, contract shortening/upcoming edit/delete/termination/atomic replacement including covered future recurring dates outside horizon; final-state coverage, allow job-only/notes/pay/gap-free replacement, explicit resolution then success. Test pre/partial/post activation integrity and existing photo/account/contract/version regression; no job schema change or contract snapshot. |

## Phase F — API, projections and shared selects (5 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [ ] T28 | T16,T24 | ActivityGroupsQuery strict validated Spatie Query Builder filters and stable sort; read-only consistent snapshot, exact 15/100 pagination, indexed membership EXISTS, bounded list/detail current/pending/final expired projection, no N+1. Focused DB/read tests. |
| [ ] T29 | T28 | Explicit list/detail resources, activity and trainer ID/name only, effective periods and HH:mm, deterministic ordering; no contract/pay/account/phone/raw timestamps/classes/counters. Arabic messages and safe known constraint/error codes (400/401/403/404/409/422/503/500), existing ApiResponse and BusinessException; verify exact shape and privacy. |
| [ ] T30 | T23–T29 | Thin controller and five exact routes with current auth/CSRF/session, permission-before-target, canonical positive IDs and Groups readiness; no GET domain writes, no deferred route, correct 201/200 write envelopes; cached/uncached route checks. |
| [ ] T31 | T14,T30 | Register groups/activeGroups in Activities, trainers in Employees with reviewed permissions and readiness. All complete eligible options, deterministic label/order, no job/pay predicate or extra params/row cap; mixed unauthorized before any provider read. Test empty/large options, upcoming, disabled/expired and future contracts. |
| [ ] T32 | T30,T31 | Native authenticated HTTP end-to-end matrix for all routes and selectors, actual permission independence, custom roles/Manager/Reception, invalid payloads/IDOR, stale authority/session/CSRF and privacy. Verify exact route and aggregate inventory (expected 21 migrations/57 routes/48 definitions/20 providers/nine essentials). Retain all baseline suites. |

## Phase G — Real concurrency, faults and integration verification (4 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [ ] T33 | T27,T32 | Actual independent MySQL8 connections and native HTTP clients/barriers: concurrent group creation for same trainer/time, same-name unique race, group update/generation race, group delete/update and activity delete/group create in both orderings. Verify actual mutex waits, current-read recheck, stable class IDs and final database consistency. |
| [ ] T34 | T33 | Native Employee stop/mode/contract mutation versus assignment/generation in both orderings; verify common manager/Employee serialization and resulting assignments/coverage, notes/pay/job safe changes and permitted explicit resolution. Assert no invalid committed state or partial Employee/contract changes. |
| [ ] T35 | T34 | Actual fault/rollback tests at group/config/class/trainer bulk writes and owner guard, native FK/unique constraints, timeout/deadlock and connection/commit outcome handling; safe 503 where applicable, no silent replay or hidden partial commit, restore/disconnect behavior and safe logging. |
| [ ] T36 | T35 | Full affected-module regression, native HTTP session/CSRF/revocation, exact localization and privacy, route/scope/activation/provisioning/cache invariants. Reconcile all functional AC evidence before performance; report blockers/failed/unrun checks without weakening assertions. |

## Phase H — Performance, final review and explicit merge (4 tasks)

| Task | Depends on | Work / evidence required |
|---|---|---|
| [ ] T37 | T36 | Measure synthetic progressive 20/100, 100/250, 200/500 activities/groups and 5k/25k/100k classes where feasible. Include skew, pending configs, 1/10 trainers, 1/50 slots, max reconciliation/bulk cases. EXPLAIN/ANALYZE actual queries, list <=3 domain SELECTs (empty 1), detail <=4, each provider one query; count authority/readiness separately. Record samples/median/P95 only when supported, payload/peak/RSS, lock wait/hold/commit and actual concurrency. Investigate deviations; no speculative infrastructure or host SLA. |
| [ ] T38 | T37 | Run mandatory exact-head full PHPUnit, focused suites, real MySQL/forward/HTTP/concurrency/fault/performance gates, Composer validate/platform/audit, Pint, cached/uncached route scope and existing guarded CI; preserve native crash diagnostics and all required checks. Record actual run/job URLs, commands/counts and exact implementation SHA. No green claim on queued/failed/unrun mandatory checks. |
| [ ] T39 | T38 | Review final implementation diff and every AC against real evidence; inventory 21/57/48/20/nine essentials, update tasks/plan if reviewed corrections needed and single living handoff, declare Ready for Review only after mandatory exact-head verification. If docs reconciliation creates a new head, verify it; record final green status in PR review, not recursive status-only commits. Document deferred owner integrations and real host/backup/restore gates. |
| [ ] T40 | T39 | Obtain explicit implementation PR merge approval, recheck reviewed exact head/base/CI, merge to develop only, verify resulting tree equals reviewed tree (or investigate differences). Record verified closure, next separate feature F03 review and no production authorization. |

## Administrative checkpoint — 2026-12-02

T01: user approved the reviewed task checklist and the preceding specification/plan direction; documentation-only scope checked against prior develop. Preserve all functional and technical verification gates. T02: exact reviewed PR #27 head CI 46758320896 successful, six Markdown files only, user-approved merge confirmed at fa9c304b5169984828dde8b9a07f9394ff86b81c; tree c9c0fb6e9c5e5dba01cdc019cdd9ce90a0ffac4b identical to reviewed head. Reconciliation of PR #28 does not complete T03 until its exact required CI and explicit merge/merged-tree check. No F02 feature acceptance evidence.

### Implementation entry — 2026-12-02

User explicitly approved merging PR #28 and starting implementation. Exact docs CI [#279](https://github.com/m-hassan00096/kids-area-api/actions/runs/46882046084) 6/6 successful at 107d2401e40527cfbab94bce6bb32c8bf44ae4a6, six Markdown-only files, clean merge. PR #28 merged into develop 33d5fb29eaac9e5bd29278bc56c2273cb9e52f12, exact same tree cdb70306ed4a6f265dc5d6906a8bce2a95002cd1; created feature/groups-weekly-schedules from that verified SHA. Static inventory of 16 existing migration files and actual preflight/permission/registry sources reviewed. T05/T06 candidate script and seventh isolated CI job added; use actual MySQL8 service, exact 16 prior migrations, real parent IDs, exact candidate five CREATE statements, metadata, native constraint violations, composite FK, NULL and 18 collation pairs, rollback of synthetic rows and baseline preservation. No migration registered; no fixture reset. All candidate checks Not Run until exact head CI; any rejected DDL or changed constraint/collation requires review before T07. Prior 6 required jobs unchanged. No claimed test pass or F02 acceptance.

### Native schema checkpoint — 2026-12-02

[CI #280 Groups job](https://github.com/m-hassan00096/kids-area-api/actions/runs/46900030495/job/143526762462) at 8693d971144d83f934d471a855233e84161ac32f: PHP 8.2.36, MySQL 8.0.46 InnoDB strict UTC, actual baseline 16 migrations/17 tables/52 routes/43 permissions/17 providers/nine essentials. Native candidate DDL completed all five CREATEs, 55 passed checks and 18 name collation/LIKE pairs; composite FK, regular/exceptional NULL identity, RESTRICT, unique and CHECK rejections verified. Prior 16 migrations and old schema/rows preserved. The formatting step failed (Pint fully qualified type/unary operator styling); full CI #280 is not green. T05/T06 native verification evidence valid; fix formatting and rerun mandatory CI, no DDL correction required. Registered five exact verified forward migrations, five explicit models, DayOfWeek/ClassStatus integer enums and Arabic labels; native actual schema/model tests reuse candidate constraints and metadata. Updated only current full-schema count/table assertions; historical forward baselines remain unchanged. T07–T10 not verified until actual tests pass. Added guarded populated 16-to-21 forward migration test preserving old rows/schema, 43 permission definitions, actual grants and five provision markers, session/employee/contract rows and synthetic photo bytes; repeat migrate no-op. No test pass claimed until CI. No change to old-table schema, API, permissions or production.

### Registered schema CI #281 — 2026-12-02

[CI #281 Groups job](https://github.com/m-hassan00096/kids-area-api/actions/runs/46901436577/job/143531817340) at `fd9399e67e879363a12c95b1df84575c9079944e`: isolated candidate DDL again passed 55 checks/18 collation pairs; candidate Pint step passed. Registered schema suite discovered all three GroupsSchemaTest methods and populated GroupsForwardMigrationTest. Actual registered constraint/collation test and model relationships/enum/defaults/UTC casts test passed; one metadata test failed before metadata verification at GroupsSchemaTest.php:30 with MySQL 1064 (SELECT migration ... OFFSET 16 without LIMIT). Suite: 2 passed, 1 failed, 187 assertions; forward migration and later formatting steps Not Run in this job because of the failed earlier step. Corrected only the test query to OFFSET 16 LIMIT 5; preserved exact total 21 and ordered five-name assertions, all candidate DDL and constraints, and all required tests. No application or migration edits, no production operation. Keep T07–T10 unchecked until corrected exact-head registered schema/forward and required CI pass. Five prior module jobs had passed when inspected; Foundation still running. No complete green or AC acceptance claim.

### Schema closure and permission catalogue candidate — 2026-12-02

[CI #282](https://github.com/m-hassan00096/kids-area-api/actions/runs/46903007588) completed **7/7 successful** on exact head 8df8d1992e63d9d5782b47cf58fd24c10f91ee59. [Groups job](https://github.com/m-hassan00096/kids-area-api/actions/runs/46903007588/job/143537462977): candidate DDL 55 checks/18 collation pairs; registered GroupsSchemaTest 3 passed/284 assertions; GroupsForwardMigrationTest 1 passed/101 assertions, exact 16 retained migration records, five new records, 17 old tables and rows preserved, synthetic photo bytes preserved, repeat migrate no-op, all new tables initially empty; scoped Pint 36 files passed. [Foundation job](https://github.com/m-hassan00096/kids-area-api/actions/runs/46903007588/job/143537463024): full PHPUnit 524 passed/71,667 assertions, native profile test_exit=0 cores=0 frame_failures=0, Pint 476 files passed. All previous required module jobs successful. T07–T10 verified at that exact head, no production compatibility or F02 acceptance claim.

T11–T14 candidate: module-owned GROUP_CATALOGUE and GROUP_RECEPTION, current catalogue 48 (prior 43 unchanged), marker activities.groups.v1, exact 5 migration records and table/column/named constraint presence with InnoDB and enforced CHECK verification, independent previous contract prerequisites, separate schemaForDependencies for absent/coherent/partial migration. Guarded new `identity:provision-activity-groups-catalogue --confirm-reviewed-upgrade` command (name follows established catalogue convention); same IdentityMutex, single transaction attempt and timeout/outcome/cache handling; existing identity.seed_prerequisites / IDENTITY_SEED_REQUIRED readiness error reused. Fresh seed adds Manager five/Reception two defaults, prior founder/bootstrap and predecessor upgrade checks kept independent; routine reseed never restores grants. Added GroupsProvisioningTest with fresh, 43-to-48, founder-less upgrade, absent/partial/complete and corrupt schema, prerequisites, direct grants/last-nine, native marker rollback/cache and lost commit acknowledgement; updated only current catalogue/seeded-Reception inventory expectations and preserved old fixtures. Actual cross-owner dependency guards integrated later T26/T27, actual authorized feature routes/providers later T30/T31, T15 mutation boundary still pending. New permission candidate and tests **Not Run** until exact head CI. No new schema/dependencies or production grants.

### Groups provisioning and mutation boundary checkpoint — 2026-12-02

[CI #283](https://github.com/m-hassan00096/kids-area-api/actions/runs/46910156422) on 7b4461948af13747ac0eed4f7fc0ddd04d38e87c: six module jobs completed successfully at inspection; Foundation full PHPUnit still running. [Groups job](https://github.com/m-hassan00096/kids-area-api/actions/runs/46910156422/job/143563073763) native DDL 55 checks/18 collation pairs, registered schema/model 3 tests/284 assertions, populated forward 1 test/101 assertions, GroupsProvisioningTest 14 passed/350 assertions and scoped Pint 142 files passed. No full green claim or completion of T11–T14 until final CI gate. T15 candidate extends existing ActivityMutation for exactly three Groups write capabilities, preserves single manager mutex/current actor/session checks, 5s lock timeout, single transaction attempt, safe rollback/unknown outcome and existing timeout restore/disconnect semantics. Calls Groups readiness only after live authority/session checks. Guarded native HTTP synthetic probe checks permissions, revoked grant, invalid session, missing activation, mutation call count, actual parent/target locking, real timeout, rollback, deadlock error mapping, lost commit acknowledgement, and rejection of unsupported capability/nested transaction. Dedicated CI uses existing test-only native profile and private crash capture with required no-core result; no changes to previous required jobs. No actual Groups routes or business Actions; full scoped Employee/contract/class domain locks and dependency guards must be implemented/verified at T21–T27 and T33–T35, not credited to this synthetic probe. New T15 tests Not Run. No production changes or merge.

### Permission phase verified and coordinator batch — 2026-12-02

[CI #283](https://github.com/m-hassan00096/kids-area-api/actions/runs/46910156422) completed **7/7 successful** at exact head 7b4461948af13747ac0eed4f7fc0ddd04d38e87c. GroupsProvisioningTest 14 passed/350 assertions; candidate DDL, registered schema, forward migration and all earlier required module gates passed. [Foundation job](https://github.com/m-hassan00096/kids-area-api/actions/runs/46910156422/job/143563074888): full PHPUnit **539 passed / 72,444 assertions**, native capture test_exit=0 cores=0 frame_failures=0; full Pint 481 files passed, route/module and scope gates successful. T11–T14 verified at this exact head; no feature AC acceptance or production compatibility claim. The next batch extends the existing ActivityMutation shared boundary to group store/update/delete, checks live actor/session before activation and mutation, and adds four guarded boundary test methods with native HTTP, exact timeout/transaction outcomes, real synthetic DML rollback and lost acknowledgement, and nested/unsupported mutation rejection. Refreshed the test-only role instance after the independent HTTP process revokes a grant, avoiding a stale fixture relation. All new T15 tests Not Run at this checkpoint; full actual group/employee/contract/class lock order must be integrated and verified with later real Actions. No public routes, schema changes, permission regrant or deployment.

## AC traceability

All ACs are from the existing [spec.md §9](spec.md#9-acceptance-criteria-not-executed). Task IDs below identify required focused evidence, not extra acceptance conditions or a substitute for complete AC review. All are currently **Not Run**; cross-cutting T38–T39 final gates apply to every AC.

| AC | Required task evidence | State |
|---|---|---|
| F02-AC01 | T08,T16,T19,T21–T24,T29,T30,T32 | Not Run |
| F02-AC02 | T16–T18,T20,T23,T24,T32 | Not Run |
| F02-AC03 | T06,T09,T23,T24,T32,T33 | Not Run |
| F02-AC04 | T07,T09,T16–T18,T23,T24,T26,T32 | Not Run |
| F02-AC05 | T19,T21–T24,T27,T29,T31,T32,T34 | Not Run |
| F02-AC06 | T18,T20,T23,T24,T32–T34 | Not Run |
| F02-AC07 | T17,T21,T22,T23,T24,T32 | Not Run |
| F02-AC08 | T09,T18,T21,T22,T24,T33 | Not Run |
| F02-AC09 | T18,T21,T22,T24,T25,T32,T35 | Not Run |
| F02-AC10 | T09,T25–T27,T32,T33,T35 | Not Run |
| F02-AC11 | T19,T27,T32,T34,T36 | Not Run |
| F02-AC12 | T15,T20–T27,T33,T34,T35 | Not Run |
| F02-AC13 | T22–T27,T35 | Not Run |
| F02-AC14 | T11–T15,T30–T32,T36 | Not Run |
| F02-AC15 | T16,T28–T32,T36,T37 | Not Run |
| F02-AC16 | T05–T10,T12,T25–T27,T32 | Not Run |
| F02-AC17 | T20,T22,T28,T31,T33,T34,T37 | Not Run |
| F02-AC18 | T05,T14,T32–T40 | Not Run |

## Current blockers and risk gates

| Gate | Status / required action |
|---|---|
| Documentation approval and merge order | T01–T03 verified; #27 and #28 explicitly merged, exact trees verified. |
| Implementation authorization | Explicitly obtained, feature branch created; T05/T06 preflight evidence pending before registered migrations. No final feature merge authorization. |
| DDL and compatibility | Candidate DDL, collation, MySQL composite FK/CHECK and forward preservation not tested. T06–T10 real MySQL gates. |
| Effective date and identity edge cases | TP-R03/R04 conservative date-only protection and same-week behavior must be checked against reviewed spec; if a material semantic conflict is found, return for approval rather than silently inventing behavior. |
| Contract/Employee and activity dependencies | Current existing Actions lack real group/class guards. Implement under existing lock/transaction boundary; readiness absent/partial/coherent transition must be verified. |
| Performance and bounds | Technical limits and global manager mutex performance are candidates to verify on synthetic data; no production SLA or automatic redesign. |
| Native PHP test profile | Prior native SIGSEGV component unresolved; existing guarded test-only profile is mitigation. No production compatibility or root-cause claim. |
| Later modules | Actual individual exception history, cancellation/substitution, independent sync, bookings/subscriptions/attendance/payroll/financial integrity require their own feature gates. Not implemented or accepted in F02. |
| Production release | Separate explicit authorization and actual host compatibility/backup/restore/controlled activation evidence required. |

## Definition of done

T01–T39 verified at applicable gates, all 18 ACs passed with actual exact-head evidence, five real new tables and protected cross-module references, no old-table structural change or new dependency, correct 57/48/20/nine inventory if unchanged from verified baseline, mandatory CI green and limitations disclosed. Ready for Review is not merged; T40 closes only after separate explicit merge approval and resulting tree verification. Do not mark complete from written plans/tests or CI status alone.

**Current state:** 14/40 verified (T01–T14), 0/18 ACs verified. T15 coordinator and guarded HTTP tests authored, exact new-head CI pending; actual domain locks and Actions pending. Draft PR #29; no feature merge, production deployment or actual provisioning.
