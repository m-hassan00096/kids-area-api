# Employees F02 — Employment Contracts Tasks

> Status: 20/32 checked. CI #266 final 4/6, Foundation 518/520, isolated lifecycle 0/1, integration 10/12, performance 2/4 (all cURL52 transport failures), dedicated Pint459 passed. Controlled bare/native socket/easy/multi vs Laravel health diagnostic candidate pending CI; no root cause proven. V1 provenance scope resolved. No AC accepted; Draft PR #26, no merge/live operations.
> Sources: [spec](spec.md), [plan](plan.md), [module](../../../docs/03-modules/employees.md), [workflow](../../../docs/02-standards/ai-workflow-rules.md).

## Execution rules
One feature branch/PR after docs merge and separate authorization. Each checkbox requires real applicable evidence; no task completed by writing docs/tests or queued CI. Guarded disposable CI MySQL only per plan; no real data/migrations/grants/deployment/backups. Existing nine essentials, dependencies, historical migrations and F01 behavior preserved. Material scope/architecture change requires review. No audit/correction/payroll/attachments, no automatic retry after uncertain commit. PR #24 merged; inactive employee restrictions and 2000-character limits approved and included. Maintain one living handoff. Written review corrections and docs merge completed in PR #25; implementation requires fresh exact-head CI at each gate. No merge inferred from task review.

## Phase A — Documentation and baseline

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T01 | — | Write/review module reference, spec, plan and tasks; verify written review corrections, F01 closure and single updated handoff after merged PR #24; verify exact docs-only diff and CI. No implementation inferred. |
| [x] T02 | T01 | Explicit authorization to merge documentation PR; recheck exact head/base and required green CI, merge to develop only, verify resulting tree. |
| [x] T03 | T02 | Obtain separate implementation authorization, create feature/employment-contracts from verified develop, open Draft implementation PR after first commit. |
| [x] T04 | T03 | Inventory actual module/Identity/middleware/tests/migrations/versions and baseline counts; verify guarded MySQL fixture; candidate DDL/constraint/FK/strict UTC preflight, stop on mismatch. |

## Phase B — Database and domain models

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T05 | T04 | Register one preflight-verified forward migration for employment_contracts, named constraints/indexes, no grant writes or destructive down. |
| [x] T06 | T04 | Implement localized integer CompensationType and derived ContractStatus enums; test business date boundaries. |
| [x] T07 | T05,T06 | EmploymentContract model, explicit casts/fillable, Employee relation, exact decimal strings, no persisted status/hire_date or audit. |
| [x] T08 | T07 | Native schema and populated forward migration tests, direct negative constraints, preserve existing rows/grants/markers/session/photos, repeat migrate no-op. |

## Phase C — Permissions and provisioning

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T09 | T08 | Add six capabilities to catalogue with Arabic aliases; separate F01 ten-key and F02 six-key grant sets, preserve previous definitions and nine essentials. |
| [x] T10 | T09 | Identity-owned additive atomic marker employees.contracts.v1, prerequisite checks and F02 activation, Manager grants only; test absent table/marker, migrated without marker and inconsistent activation states. |
| [x] T11 | T10 | Wire reviewed command, seeder/bootstrap ordering; no repeat regrant, preserve old grants and activation. |
| [x] T12 | T11 | Actual provisioning tests: fresh/upgrade, missing prerequisites, rollback/unknown outcome, revoked grants, no-op repeat, cache, nine viable admin; preserve existing suites. |

## Phase D — Validation and mutation boundary

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T13 | T08,T12 | Strict FormRequests for JSON fields, dates, amounts, types, version, 2000-character text limits, DELETE query and list allowlists, localized 422; reject extra fields/files. Extend NormalizeEmployeesInput only on exact F02 routes; preserve F01 transport. |
| [x] T14 | T12,T13 | Extend EmployeeMutation/current staff checks with contract operations, conditional terminate permission, existing lock order and one attempt/5s wait; preserve outcome tracking and F01. |
| [x] T15 | T14 | Authoritative overlap checker and version comparison, captured business date after locks, scoped contract locks, test boundary/null/current reads. |
| [x] T16 | T14,T15 | Safe named constraint/error mapping and Arabic translations; sensitive query/body/exception protections, no-store and no salary logging. |

## Phase E — Business actions

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T17 | T16 | Create contract for active employee; exact terms, historical gaps/future, no overlap, version1; actual action tests. |
| [ ] T18 | T17 | Atomic confirmed replacement of eligible active open predecessor only, ID/version/reason and dual permissions, no historical shortening except same-day replacement; rollback if new insert fails. |
| [x] T19 | T16 | Update upcoming terms for active employees with valid new start >= today; inactive employee or started contract notes-only; no-op and version behavior, locked current state recheck. |
| [ ] T20 | T16 | Terminate active contract only, reason and end >= today, shorten not extend, no reopen/backdate; version check. |
| [x] T21 | T16 | Delete upcoming unprotected contract only, version check; no automatic reopening. |
| [x] T22 | T17–T21 | Protect employee deletion under current lock with indexed contract check and real RESTRICT FK; handle preactivation table absence, migrated schema without marker and inconsistent marker safely; preserve photo/account behavior. |

## Phase F — API and integration

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [ ] T23 | T08,T13 | Contract queries with strict Spatie filters, stable sort, 15/100 pagination and derived status; bounded reads. |
| [ ] T24 | T23 | Explicit list/detail resources, canonical money strings, employee detail hireDate MIN only after F02 activation (exact F01 shape before activation); unchanged employee list/account projection. |
| [ ] T25 | T17–T24 | Thin controller and six nested routes; extend RequireEmployeesCapability for distinct positive contract ID without overwriting employee target, permissions before scoped lookup, JSON-only transport, activation and response envelopes; verify route cache. |
| [ ] T26 | T12,T25 | Two enum Select providers, reviewed authorization, all-or-nothing registry, existing providers intact; no contract reads. |

## Phase G — Integration, security and reliability

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [ ] T27 | T26 | Actual HTTP business scenarios, inactive edit matrix, all input/response contracts including query-only DELETE/index filters, 2000-character text limits and date/timezone boundaries; preserve F01 transport. |
| [ ] T28 | T27 | Authorization/IDOR/compound permissions, session/CSRF, no salary leakage, Select mixed denial and no-store tests. |
| [ ] T29 | T28 | Independent MySQL connections: overlapping create/renewal, stale updates, delete/stop races, fresh permission/session revocation, timeout; verify final state. |
| [ ] T30 | T29 | Actual fault injection between closure and insert and at commit/cleanup boundaries; prove atomic rollback/known commit/unknown safe outcome, no replay. |

## Phase H — Performance and final delivery

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [ ] T31 | T30 | Four synthetic scales, EXPLAIN/ANALYZE, query counts/memory/lock wait, F01 unchanged reads, full regression/Pint/route cache/Composer/exact-head CI; record real results. |
| [ ] T32 | T31 | Review exact implementation head, all 24 ACs/evidence/inventory, update living handoff, explicit final merge authorization only to develop; verify resulting tree. |

## AC traceability

| AC | Tasks | State |
|---|---|---|
| AC01 | T06,T17,T27 | Not Run |
| AC02 | T05,T13,T27 | Not Run |
| AC03 | T05,T13,T27 | Not Run |
| AC04 | T17,T18,T27 | Not Run |
| AC05 | T15,T17,T29 | Not Run |
| AC06 | T18,T27 | Not Run |
| AC07 | T18,T30 | Not Run |
| AC08 | T19,T27 | Not Run |
| AC09 | T19,T27 | Not Run |
| AC10 | T20,T27 | Not Run |
| AC11 | T21,T27 | Not Run |
| AC12 | T22,T29 | Not Run |
| AC13 | T17,T27 | Not Run |
| AC14 | T24,T27 | Not Run |
| AC15 | T06,T23,T24,T27 | Not Run |
| AC16 | T15,T19,T29 | Not Run |
| AC17 | T09–T14,T28 | Not Run |
| AC18 | T24,T28 | Not Run |
| AC19 | T23,T27 | Not Run |
| AC20 | T26,T28 | Not Run |
| AC21 | T29 | Not Run |
| AC22 | T05,T08 | Not Run |
| AC23 | T31 | Not Run |
| AC24 | T31,T32 | Not Run |

## Definition of done
All 32 tasks verified at applicable gate, all 24 backend ACs passed, actual MySQL schema/forward/HTTP/authorization/race/fault/performance evidence, full regression and exact-head required CI, Pint/route cache/Composer checks, actual inventory and handoff. Expected 16 migrations, 52 routes, 43 definitions, 17 providers, nine essentials; verify not assume. Separate explicit final merge. Existing production release gates remain open; synthetic evidence does not verify actual hosting or deployment.

## Phase A verified; Phase B candidate

Docs PR #25 merged and verified at `51b94e6add2f033f824521ffae799f320c0ed1d1`; implementation separately authorized and Draft PR #26 opened. Exact head `727846376eef2208193c4bcfff84e75315d05e38`, [CI 46469535849](https://github.com/m-hassan00096/kids-area-api/actions/runs/46469535849), contract job 142027333328: PHP 8.2.36/MySQL 8.0.46 strict UTC/InnoDB, exact 15/46/37/15 baseline, verified 14 columns/four indexes/three RESTRICT FKs/six enforced CHECKs, 28/28 cases, all baseline schema/rows/migration records preserved after rollback. All six jobs green; Foundation 482/58,349, Pint420. Initial 3819 invalid-type assertion fixed to accept either of the two exact violated CHECK names, no DDL change. T01–T04 checked. T05–T08 authored: one forward-only preflight-identical migration, int-backed localized enums, explicit model/casts and relationships, actual schema and populated forward tests including synthetic public/private photo references/bytes; current migration counts updated, prior historical fixtures unchanged. Actual test evidence pending, no F02 AC marked Passed. T09 depends on successful T08. No production operation or merge.

## Phase B verified; Phase C candidate

Exact Phase B head `3fd17b221d9e395730197db61c3686e546ddf1f7`, [CI 46484312393](https://github.com/m-hassan00096/kids-area-api/actions/runs/46484312393) 6/6 green. Initial run 46481389786 passed contract schema/model (3/158) and populated forward migration (1/80) but three jobs failed the unchanged exact table inventory in IdentityScopeTest. Repaired only the approved table inventory and added absence assertions (no stored status, deleted_at or employee hire_date). Final contract job 142079657285: 28/28 candidate cases, actual 3/158 and 1/80, all prior 15 migration records, tables/rows/roles/grants/markers/session and synthetic public/private photo bytes preserved, repeat no-op. Foundation job 142079656617: 486/58,331, Pint426. T05–T08 verified. T09–T12 authored: separate F01 ten and F02 six keys, full 43 definitions, separate activation and marker, Manager-only additive explicit upgrade, existing F01 no-regrant and fresh atomic seed/Bootstrap gates, Arabic CLI and errors, native provisioning/transition/rollback/uncertain outcome/concurrency tests. Current catalogue inventory assertions updated, frozen historical baseline counts retained. F01 pre-bootstrap no-op checks only its original catalogue after explicit F02 definition seed. Actual Phase C test evidence pending; no F02 acceptance criterion accepted. Do not begin T13 until this checkpoint passes. No live grants, merge, deployment or schema changes beyond the already verified 000016 on this branch.

## Phase C verified; combined Phases D/E candidate

Exact Phase C head `1810ef080471f705990c61689a5ac0a5e3cb488d`, [CI 46513808047](https://github.com/m-hassan00096/kids-area-api/actions/runs/46513808047) 6/6 green. Original run 46487577245 dedicated contract job passed, three old regressions failed because SelectRegistryProviderTest expected 36 instead of 42 valid permissions after rejecting a malformed entry. Repair changed only that test and checked the exact remaining key set. Contract job 142183878152 passed 28 candidate checks, registered schema/model 3/158, forward migration 1/80 and provisioning/concurrency 13/329; Foundation job 142183878149 500/58,958; Pint431. T09–T12 verified. User requested larger connected implementation batches. T13–T22 candidate authored together: strict canonical input and FormRequests, exact nested transport normalization and distinct ID, independent F02 activation, existing EmployeeMutation fresh authority/one transaction/lock order, scoped authoritative overlap read and business date captured after locks, unsigned version/no-op/overflow, named constraint handling, private no-store/redaction, four Actions and Employee deletion guard across activation states. Guarded HTTP test probes (not production contract endpoints) exercise validation, exact decimal data, overlapping and replacement terms, rollback, stale/overflow versions, inactive/started restrictions, termination, future deletion, nested scoping, dual permission and employee reference transitions. Dedicated CI step precedes full-regression acceptance. No production contract route, resource, select or AC accepted. Termination reason and last-editor metadata follow current approved 14-column plan; independent termination actor/time retention across later notes edits remains a material design review item before final acceptance of T18/T20. No schema expansion or audit infrastructure authorized. T13–T22 stay unchecked until actual exact-head evidence and applicable review; no bypass of final merge or production gates.

## Combined D/E first CI and targeted repair

CI 46518631139 on `c6d8207d8e338b13d5675ad7e109af695feaf9d1`, dedicated job 142200997778: candidate schema/model 3/158, populated forward 1/80, provisioning/race 13/329 passed. EmploymentContractActionsTest: 3 passed, 1 failed (288 assertions), confirmed replacement expected 201 but got TypeError/500 at line 99; four other guarded module jobs succeeded, Foundation still running at review. Candidate repair replaces the replacement-only Carbon parse/date subtraction with clock-independent validated UTC calendar arithmetic using DateTimeImmutable, adds leap/non-leap/year boundaries, and strengthens the synthetic insert fault to prove predecessor DML, version and reason were present in the same transaction before fault, requires RuntimeException (not an accidental TypeError) and verifies rollback. Test-only exception class/location diagnostics expose no messages or data. Root-cause hypothesis not yet proven by CI. T13–T22 remain unchecked, 12/32 verified, 0/24 ACs. No production migration, merge or new API route.

## D/E repair targeted evidence and F/G gated candidate

Exact repair head `8c8c85756a95eddb66c2c6e21650e724cbdcbacf`, [CI 46520998928](https://github.com/m-hassan00096/kids-area-api/actions/runs/46520998928), dedicated job 142209416197: candidate 28/28, actual schema/model 3/158, populated forward 1/80, provisioning/race 13/329, action suite 4/317 including verified native predecessor DML before injected fault and exact rollback, Pint447. Four other guarded module jobs passed, Foundation running at candidate creation. Exact-head full regression still required before promotion or checking T13–T22. User requested a larger connected batch: candidate T23–T30 authors explicit Spatie query filtering/sorting and primary repeatable-read snapshot, scoped resources/employee detail MIN hireDate only when activated, six actual nested routes, two authorized enum Select providers, exact inventory checks (52 routes/17 providers with prior 16 migrations/43 permissions/nine essentials), and 11 new registered HTTP, authorization, independent native MySQL race and fault cases. CI explicitly lists and executes all 11; no results yet. Historical baseline migrations and preflight fixture data retained. Current written scope explicitly tracks termination reason and creator/last editor only (TP03/TP04), not independent termination actor/time or audit history; earlier provenance review remains disclosed before final acceptance, no schema changes. If Foundation succeeds, review exact candidate diff and promote to the approved branch, reconcile checked tasks using only applicable evidence, then verify new exact-head CI and repair. No merge, deployment, live migration/grant, or final acceptance.

## D/E full gate passed; F/G promotion

Exact repair head `8c8c85756a95eddb66c2c6e21650e724cbdcbacf`, [CI 46520998928](https://github.com/m-hassan00096/kids-area-api/actions/runs/46520998928) completed 6/6 successful. Foundation job 142209415462: 504/59,343, Pint447, route cache successful; dedicated job 142209416197 action tests 4/317. T13–T17,T19,T21–T22 checked against written scope. T18/T20 tested successfully for current reason/last-editor semantics but deliberately left unchecked pending final resolution of independent termination actor/time; no new audit/schema change made. This review item does not require changing the F/G interface or preventing independent API testing. Prior F/G candidate `04642b58a13d2f860761032cebb0da5bbbe47b8d` exact 23-file diff directly ahead of repair, verified and promoted with this documentation reconciliation; new exact-head CI still required. T23–T30 authored, not yet checked. T31–T32 pending. All 24 ACs remain Not Run until mapped final evidence. No automatic merge, no production actions.

## F/G first CI and performance candidate

CI 46526113397 exact head `a134081083fadbef7eb818d773432ca9dc8ec84a`: Employment Contracts job 142227465256 passed prior 28 candidate checks, schema/model 3/158, forward 1/80, provisioning 13/329, actions 4/317; real-route F/G 10 passed / 1 failed, 1,804 assertions. All three API scenarios, both authorization/privacy scenarios, both fault scenarios and three of four independent race scenarios passed. Failure: pure permission revoke had no dirty role row, so the `hold-role-write` barrier never fired; candidate pauses on actual pivot DELETE, separates role disable retaining original grants, asserts final permissions/role/auth generation/session and zero contract writes. Employees job 142227465286 failed outdated exact activated hireDate=null projection; Family job 142227464580 failed outdated 15-provider inventory; repair only updates exact expected approved fields/keys. Customer/Activity succeeded; Foundation full run still in progress at candidate creation. T31 authored as test-only addition in same batch, dedicated CI step after integration succeeds. Four scales 200/500/2,000/10,000 employees and five contracts each, 10% linked staff, six equivalent MySQL EXPLAIN + EXPLAIN ANALYZE shapes, 13 read cases incl unchanged F01 list and indexed hireDate, five write cases, three samples per case and independent two-client contention with measured native wait/lock/commit/transaction and peak memory. No index or runtime schema change, no SLA claim, no test weakening. Actual results pending. 20/32 checked, no new AC accepted. T18/T20 open on provenance review, approved plan explicitly specifies creation/last editor only; no audit/extra metadata change. T32 requires explicit final review and approval before merge.

## F/G regression repair verified; HTTP transport diagnostic and independent T31 evidence

CI 46528547176 at `dbbcfa6e84fa2216c93cea46df053b20ffe88d98`: Family 142236024964, Employees 142236025513, Customer 142236025581, Activity 142236025373 passed. Contract job 142236025766 prior schema/forward/provision/action checks passed, F/G 10 passed / 1 error (1,439 assertions): all 4 native races passed including permission pivot revocation and role-disable session invalidation; API and fault suites passed, authorization matrix passed. The second authorization/privacy test interrupted in AuthenticationPendingRequest::finish with generic synthetic HTTP transport RuntimeException; no HTTP status/cURL errno or exact failing request captured. This test passed on 46526113397. Do not call it proven flaky or a business defect. Candidate changes only test harness and CI/docs: drain process pipes on request entry/completion, preserve safe diagnostic categories, report method/errno/status/elapsed/process state on transport failure without payload, URL, cookies or raw exception text, never retry a request. Performance and Pint independently run after the domain prerequisite succeeds even if F/G integration fails; job still fails on any failed step, no continue-on-error or weakening. Guarded disposable tests reset their own fixture; no runtime change. Foundation still running at observation. T23–T31 remain pending, 20/32 checked, 0/24 ACs accepted. Written spec/plan explicitly track creator and last editor only, no API actor/timestamps or audit. Independent termination provenance remains an open design decision; no schema change authorized. No production or merge.

## CI #263 measured evidence and transport isolation candidate

Dedicated contract job 142243437631 on `45a2e8aa3a36d843edeaf05ac62b705e6ded5df8` passed schema/model 3/158, forward 1/80, provisioning/race 13/329, actions 4/317, real routes 11/1517, performance 4/8625, 28/28 candidate DDL, Pint459. Four legacy jobs passed. Foundation 142243437402 518 passed/1 transport error (69,359 assertions); cURL 52 GET status0 elapsed 1037.2ms server running in activation/calendar scenario, not previous auth test. Overall 5/6. [verification-evidence.md](verification-evidence.md) records actual medians, native plans, query/memory/lock measurements and all 24 AC evidence candidates. No speculative index recommended; global Manager lock span grows with linked staff and warrants measured future review. Candidate test-only direct loopback HTTP/1.1 fresh sockets/no proxy/no reuse and numeric router stage diagnostics, no retry or assertion change, exact cause still unknown. Official task/AC checks unchanged until full gate. Written approved TP03/TP04 explicitly retain creator/last editor only; independent termination provenance limitation disclosed, recommendation to preserve V1 scope subject to final review. No audit/new columns, no merge/live action.

## CI #264 review and lifecycle/transport evidence candidate

CI #264 at `9f3fc7c6b979b8adf7e4e07a54f789944338e622`, contract job 142255780262: API, authorization, faults and three of four race cases passed (10/11, 1,840 assertions). Employee delete/stop versus contract creation failed at generic first-barrier timeout, no exact subcase/result captured. Performance passed all four scales again (4/8,625); Pint459; previous schema/provision/actions passed. Foundation still running at review. Test-only candidate: continually drain child pipes during synchronous/multi HTTP, remove pending/handle callback reference cycle, fail immediately on actual transfer error or premature completion before a required native barrier with safe numeric trace/phase and fixed race case labels. Keep timeout, independent SQL connections and all lock/business assertions, no retry or waived failure. Add direct registered-route lifecycle test linking account to employee with contract, termination while account active, employee stop/login disable without terms change, rehire/earliest hireDate, explicit account re-enable and expired notes by different authorized editor preserving reason/end/creator. User agreed to proceed with written V1 creator/last-editor+reason semantics (no independent termination provenance fields); record canonical scope clarification, not final merge authorization. All new evidence must pass exact-head CI. No runtime/schema or dependency changes.

## CI #265 failed-job rerun and authorized diagnostic candidate (2026-12-01)

Exact tested head `067ed983380dc4bea0b7e82b4b830a4570c5b21f`, [CI #265 attempt 1](https://github.com/m-hassan00096/kids-area-api/actions/runs/46535021857/attempts/1): Foundation 520/69,975, Pint459 and Composer/route cache passed; dedicated integration 8/12, 1,503 assertions, four cURL52 errors. [Attempt 2](https://github.com/m-hassan00096/kids-area-api/actions/runs/46535021857/attempts/2), dedicated job 142272090231: 11/12, 1,560 assertions; all 4 native race, 2 fault, 2 authorization/privacy and 3 API methods passed; performance 4/8,646, candidate DDL and schema/model 3/158, forward 1/80, provisioning 13/329, actions 4/317, formatting passed. Both attempts overall 5/6. Remaining failure is registered linked account lifecycle/rehire/reason retention: trace 4 POST (by source inspection, linked employee account creation), cURL52, HTTP status 0, elapsed 931.8ms, server running, phase entered only. The same method passed in attempt 1 Foundation; do not infer a business failure, successful commit, or proven harness-only defect. Keep both attempts visible.

User authorized test-only diagnostic follow-up on PR #26. Candidate adds correlated request capture, app load, kernel bootstrap, guarded DB config/native verification, fixture and kernel entry checkpoints, numeric fatal category and shutdown marker, and child exit-code/signal diagnostics if the process stopped. No new request data logging, no runtime change, no retry/timeout change. A separate exact lifecycle filter runs once on the guarded disposable CI fixture before the unchanged 12-method integration suite; each step must pass, and integration/performance/Pint still run after successful domain gate even if the isolated test fails. No test or guard is waived. New exact-head CI evidence pending; inspect the last observed phase/fatal/exit data if failure recurs. 20/32 tasks checked and 0/24 formal ACs accepted; T32/merge blocked. Approved V1 creator/last editor plus termination reason remains unchanged. No develop/production/deployment change.

## CI #266 final evidence and transport isolation candidate (2026-12-01)

Exact head `70bab67deef1df7f0cbf899f5b0422c366400ca3`, [CI #266](https://github.com/m-hassan00096/kids-area-api/actions/runs/46627143358): **4/6 jobs succeeded** (Activity Catalogue, Customer, Family, Employees). Contract job 142571764709: DDL/schema/model 3/158, forward 1/80, provisioning 13/329, Actions 4/317, Pint459 passed; isolated lifecycle 0/1 (26 assertions, trace4 account POST, 1231.4ms, last handling); actual integration 10/12 (1694 assertions: predecessor fault POST 1175.3ms last bootstrapping, stale edit race PUT 1214.7ms last handling); performance 2/4 (6089 assertions: 200 employees GET 1210.5ms last bootstrapping, 2000 employees POST 1183.3ms last handling). Foundation job 142571764544 518/520, 69452 assertions: confirmed replacement POST 774.1ms last handling and activation/calendar GET 690.1ms last bootstrapping. Focused auth 41/1679, Identity 76/1791, users/avatars/selects 80/8080, Roles 35/7159 passed. Foundation Pint/route-cache final steps not run after PHPUnit failed. All seven transport failures cURL52/status0; no fatal/shutdown/exit/signal observed at initial snapshot. Lifecycle passed in the full integration and Foundation runs; performance 4/4 passed in Foundation. No proven business logic defect or proven infrastructure-only cause. Keep failed steps visible.

User authorized continuing diagnosis. Candidate introduces one guarded diagnostic preflight, independent of contract domain results after the native schema gate. A separate bare PHP CLI router serves fixed synthetic GET/POST replies without Composer, Laravel, sessions or DB access. Compare 24 distinct requests in each of five modes: native socket (no cURL), same prepared libcurl easy handle, existing browser multi loop against bare router, and easy/multi against existing Laravel /up health route. Bare delays fixed at 0/20/100/900/1300ms; each mode uses a fresh server, stops on first failure, and all modes are attempted independently. These are finite diagnostic samples, not a load test or proof of absence of a defect. Parent verifies actual CI-only MySQL 8 principal and fixture; no migration or business writes in the probe. Actual test harness adds connect/start-transfer timings and at most 500ms of post-error observation for cURL52 only, without replay, timeout change or changing the failed outcome. Existing routes, tests, race barriers, performance and formatting gates preserved. The comparison must be run and its results read before changing runtime or claiming a cause. No additional package, production operation or merge. T01–T17,T19,T21–T22 checked (20/32), 0/24 ACs accepted, T32 blocked.
