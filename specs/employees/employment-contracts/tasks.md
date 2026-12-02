# Employees F02 — Employment Contracts Tasks

> Status: Completed — 32/32 tasks and 24/24 backend ACs verified. PR #26 explicitly approved and merged to develop c3488000c9d90c27ef4783d46998a3958274eb8e; exact CI #274 head 11414c6 passed 6/6, merged tree identical. Native test-only mitigation verified; earlier native component unresolved. No production authorization.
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
| [x] T18 | T17 | Atomic confirmed replacement of eligible active open predecessor only, ID/version/reason and dual permissions, no historical shortening except same-day replacement; rollback if new insert fails. |
| [x] T19 | T16 | Update upcoming terms for active employees with valid new start >= today; inactive employee or started contract notes-only; no-op and version behavior, locked current state recheck. |
| [x] T20 | T16 | Terminate active contract only, reason and end >= today, shorten not extend, no reopen/backdate; version check. |
| [x] T21 | T16 | Delete upcoming unprotected contract only, version check; no automatic reopening. |
| [x] T22 | T17–T21 | Protect employee deletion under current lock with indexed contract check and real RESTRICT FK; handle preactivation table absence, migrated schema without marker and inconsistent marker safely; preserve photo/account behavior. |

## Phase F — API and integration

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T23 | T08,T13 | Contract queries with strict Spatie filters, stable sort, 15/100 pagination and derived status; bounded reads. |
| [x] T24 | T23 | Explicit list/detail resources, canonical money strings, employee detail hireDate MIN only after F02 activation (exact F01 shape before activation); unchanged employee list/account projection. |
| [x] T25 | T17–T24 | Thin controller and six nested routes; extend RequireEmployeesCapability for distinct positive contract ID without overwriting employee target, permissions before scoped lookup, JSON-only transport, activation and response envelopes; verify route cache. |
| [x] T26 | T12,T25 | Two enum Select providers, reviewed authorization, all-or-nothing registry, existing providers intact; no contract reads. |

## Phase G — Integration, security and reliability

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T27 | T26 | Actual HTTP business scenarios, inactive edit matrix, all input/response contracts including query-only DELETE/index filters, 2000-character text limits and date/timezone boundaries; preserve F01 transport. |
| [x] T28 | T27 | Authorization/IDOR/compound permissions, session/CSRF, no salary leakage, Select mixed denial and no-store tests. |
| [x] T29 | T28 | Independent MySQL connections: overlapping create/renewal, stale updates, delete/stop races, fresh permission/session revocation, timeout; verify final state. |
| [x] T30 | T29 | Actual fault injection between closure and insert and at commit/cleanup boundaries; prove atomic rollback/known commit/unknown safe outcome, no replay. |

## Phase H — Performance and final delivery

| Task | Dependencies | Work and required evidence |
|---|---|---|
| [x] T31 | T30 | Four synthetic scales, EXPLAIN/ANALYZE, query counts/memory/lock wait, F01 unchanged reads, full regression/Pint/route cache/Composer/exact-head CI; record real results. |
| [x] T32 | T31 | Review exact implementation head, all 24 ACs/evidence/inventory, update living handoff, explicit final merge authorization only to develop; verify resulting tree. |

## AC traceability

| AC | Tasks | State |
|---|---|---|
| AC01 | T06,T17,T27 | Passed (#267) |
| AC02 | T05,T13,T27 | Passed (#267) |
| AC03 | T05,T13,T27 | Passed (#267) |
| AC04 | T17,T18,T27 | Passed (#267) |
| AC05 | T15,T17,T29 | Passed (#267) |
| AC06 | T18,T27 | Passed (#267) |
| AC07 | T18,T30 | Passed (#267) |
| AC08 | T19,T27 | Passed (#267) |
| AC09 | T19,T27 | Passed (#267) |
| AC10 | T20,T27 | Passed (#267) |
| AC11 | T21,T27 | Passed (#267) |
| AC12 | T22,T29 | Passed (#267) |
| AC13 | T17,T27 | Passed (#267) |
| AC14 | T24,T27 | Passed (#267) |
| AC15 | T06,T23,T24,T27 | Passed (#267) |
| AC16 | T15,T19,T29 | Passed (#267) |
| AC17 | T09–T14,T28 | Passed (#267) |
| AC18 | T24,T28 | Passed (#267) |
| AC19 | T23,T27 | Passed (#267) |
| AC20 | T26,T28 | Passed (#267) |
| AC21 | T29 | Passed (#267) |
| AC22 | T05,T08 | Passed (#267) |
| AC23 | T31 | Passed (#267) |
| AC24 | T31,T32 | Passed (#274; merged tree verified; earlier failures retained) |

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

## CI #267 — exact implementation verification and final acceptance review (2026-12-01)

Exact implementation head `abb010f5b775b39f8cb8b4ed3aca25d8e9caabe5`, [CI #267](https://github.com/m-hassan00096/kids-area-api/actions/runs/46640954981) completed **6/6 successful**. Contract job [142619659596](https://github.com/m-hassan00096/kids-area-api/actions/runs/46640954981/job/142619659596), Foundation job [142619659526](https://github.com/m-hassan00096/kids-area-api/actions/runs/46640954981/job/142619659526), Family 142619659083, Activity 142619659788, Customer 142619659848, Employees 142619659849. PHP 8.2.36, MySQL 8.0.46, Linux, libcurl 8.18.0. Candidate DDL 28/28; actual schema/model 3/158, populated forward 1/80, provisioning/concurrency 13/329, Actions 4/317, isolated registered lifecycle 1/130, actual integration 12/1677 (4 API, 2 authorization/privacy, 4 independent race, 2 fault methods), performance 4/8650, Pint461. Foundation focused Activity 19/535 and API 16/1568, Activity performance 2/1226, Authentication 41/1694, Identity 76/1791, Users/Avatar/Select 80/8128, Roles 35/7202, full PHPUnit **520/69894**, Pint461; Composer validate/platform/audit successful (no reported security advisory); cached and uncached 52 routes, module/scope checks passed. All required checks green. The approved inventory is verified against actual tests and logs: 16 migrations (one new 000016, old 15 preserved), 52 routes, 43 permission definitions, 17 booted providers, nine essentials unchanged; 14 contract columns, four indexes, three restrictive FKs, six CHECKs. Exact comparison to approved develop shows one new migration and no dependency/module-manifest changes.

### Transport isolation and residual risk
All 120/120 distinct requests succeeded: bare_socket 24/24, bare_easy 24/24, bare_multi 24/24 (maximum observed 1301ms each; fixed synthetic delays up to 1300ms); laravel_easy 24/24 (max 293.8ms), laravel_multi 24/24 (max 292.2ms). Isolated lifecycle and full integration/Regression all passed, including previously failing tests. **The root cause of the earlier intermittent cURL52 is not established and no causal fix is claimed.** Earlier #265/#266 failure evidence remains above; finite isolated samples cannot establish permanent reliability or a production SLA. No retry, test waiver, timeout change, runtime change, or new dependencies. Retain diagnostics and treat any new transport failure as a real gate failure, not an acceptable flaky retry. Documentation-only reconciliation below triggers a fresh exact-head CI as a further verification checkpoint, not an attempt to overwrite failed history.

### T31 measured performance at exact successful head
HTTP wall medians (ms); three samples per case; five contracts per employee, 10% linked staff, 13 read cases and five writes at each scale. No production load/SLA inference.

| Employees | Contracts | Contract list | Contract detail | Employee list 100/page | Employee detail hireDate | Static selects |
|---:|---:|---:|---:|---:|---:|---:|
| 200 | 1000 | 49.818 | 35.735 | 31.767 | 33.537 | 26.551 |
| 500 | 2500 | 45.708 | 32.594 | 30.596 | 31.268 | 24.860 |
| 2000 | 10000 | 48.950 | 35.299 | 35.546 | 34.082 | 26.178 |
| 10000 | 50000 | 48.786 | 33.430 | 31.444 | 31.209 | 25.576 |

| Write | 200 | 500 | 2000 | 10000 | 10000 Manager lock median | 10000 transaction median | Total SQL |
|---|---:|---:|---:|---:|---:|---:|---:|
| create | 69.466 | 68.231 | 79.869 | 130.135 | 102.180 | 102.937 | 78 |
| edit | 71.518 | 67.899 | 81.681 | 144.865 | 112.482 | 113.297 | 78 |
| delete | 67.313 | 65.360 | 72.230 | 101.044 | 71.687 | 72.527 | 78 |
| terminate | 69.417 | 65.874 | 73.301 | 102.147 | 71.799 | 72.613 | 78 |
| replacement | 69.974 | 70.801 | 79.509 | 134.002 | 105.491 | 106.285 | 79 |

| Employees | Second client lock wait range (ms) | Two-client pair wall range (ms) |
|---:|---:|---:|
| 200 | 28.793–35.595 | 226.010–287.637 |
| 500 | 26.154–35.953 | 225.143–265.531 |
| 2000 | 30.712–42.039 | 245.636–286.215 |
| 10000 | 38.573–52.855 | 306.312–346.531 |

Largest fixture (50,000 contracts) equivalent EXPLAIN/ANALYZE evidence:

| Shape | Index / access | Actual plan observation |
|---|---|---|
| count | uq_contracts_employee_start / ref | -> Aggregate: count(0)  (cost=1.25 rows=1) (actual time=0.00942..0.00947 rows=1 loops=1)
    -> Covering index lookup on employment_contracts using uq_contracts_employee_start (employee_id=1)  (cost=0.752 rows=5) (actual time=0.00622..0.00794 rows=5 loops=1)
 |
| page | uq_contracts_employee_start / ref | -> Limit: 15 row(s)  (cost=1.25 rows=5) (actual time=0.0202..0.0221 rows=5 loops=1)
    -> Index lookup on employment_contracts using uq_contracts_employee_start (employee_id=1) (reverse)  (cost=1.25 rows=5) (actual time=0.0198..0.0214 rows=5 loops=1)
 |
| detail | PRIMARY / const | -> Limit: 1 row(s)  (cost=0..0 rows=1) (actual time=571e-6..631e-6 rows=1 loops=1)
    -> Rows fetched before execution  (cost=0..0 rows=1) (actual time=61e-6..61e-6 rows=1 loops=1)
 |
| active | uq_contracts_employee_start / range | -> Limit: 15 row(s)  (cost=1.61 rows=1.2) (actual time=0.0177..0.0198 rows=1 loops=1)
    -> Filter: ((employment_contracts.end_date is null) or (employment_contracts.end_date >= DATE'2026-12-01'))  (cost=1.61 rows=1.2) (actual time=0.0174..0.0194 rows=1 loops=1)
        -> Index range scan on employment_contracts using uq_contracts_employee_start over (employee_id = 1 AND start_date <= '2026-12-01') (reverse), with index condition: ((employment_contracts.employee_id = 1) and (employment_contracts.start_date <= DATE'2026-12-01'))  (cost=1.61 rows=3) (actual time=0.0166..0.0181 rows=3 loops=1)
 |
| hire_date | optimized away / optimized away | -> Rows fetched before execution  (cost=0..0 rows=1) (actual time=80e-6..120e-6 rows=1 loops=1)
 |
| overlap | uq_contracts_employee_start / range | -> Sort: employment_contracts.id  (cost=2.06 rows=4) (actual time=0.0278..0.0279 rows=1 loops=1)
    -> Filter: ((employment_contracts.end_date is null) or (employment_contracts.end_date >= DATE'2026-12-21'))  (cost=2.06 rows=4) (actual time=0.0207..0.0215 rows=1 loops=1)
        -> Index range scan on employment_contracts using uq_contracts_employee_start over (employee_id = 1 AND start_date <= '2026-12-26'), with index condition: ((employment_contracts.employee_id = 1) and (employment_contracts.start_date <= DATE'2026-12-26'))  (cost=2.06 rows=4) (actual time=0.0123..0.0202 rows=4 loops=1)
 |

Contract default list has two contract-domain reads / 27 total statements, detail one / 26, employee list zero contract-domain reads / 15 total, employee detail indexed MIN one / 25, static Selects zero contract-domain reads / 15 total. Largest default list median PHP peak 4 MiB, detail 2 MiB, writes 6 MiB. Global Manager lock create median grows from 38.509ms at 200 employees to 102.180ms at 10,000; shared authority/viability work remains a measured scaling watchpoint. Maintain existing serialization; no new index, cache, or lock change justified on these fixtures. Extremely long individual histories/high write concurrency and operational host/backup/restore remain outside these measurements.

### Acceptance traceability — final tested implementation evidence

| AC | Actual source evidence in #267 (suite names abbreviated) | State at tested implementation head |
|---|---|---|
| AC01 | Actions::native_contract_input_transport_and_exact_compensation; API queries/projections; Schema three types | Passed |
| AC02 | 28 candidate DDL cases; actual Schema negative writes; Actions strict JSON/type/decimal/unused field rejection | Passed |
| AC03 | Schema inclusive dates; Actions one-day and invalid range/input cases; API Cairo midnight | Passed |
| AC04 | Actions historical gaps/future creation and rejected backdated replacement; API out-of-order retained starts | Passed |
| AC05 | Actions open overlap and finite inclusive end-boundary update rejection; Race overlapping create and confirmed renewal | Passed |
| AC06 | Actions stale/mismatched confirmation and actual replacement, Authorization dual permission, API mutation, Race renewal | Passed |
| AC07 | Actions verified predecessor update before injected insert fault and exact snapshot rollback; Fault actual route rollback and lost commit acknowledgement | Passed |
| AC08 | Actions future terms/no-op/overlap/inactive matrix; API registered future edit, inactive full-form denial and notes-only | Passed |
| AC09 | Actions started terms denial/notes-only; API lifecycle expired notes edited by different staff without rewriting financial terms | Passed |
| AC10 | Actions active shortening, blank reason/backdate/extension rejection and retained reason; API termination/lifecycle; V1 creator/last-editor semantics only | Passed |
| AC11 | Actions and API upcoming hard delete/version checks, predecessor not reopened; Race stale delete | Passed |
| AC12 | Schema named RESTRICT FK; Actions preactivation/migrated guard; API employee reference rejection; Race both employee-delete interleavings | Passed |
| AC13 | Actions inactive creation/terms restrictions; registered lifecycle account link, termination while active, stop/login revocation, explicit re-enable and independent contracts; Race stop vs create | Passed |
| AC14 | API null/future/earliest retained hireDate, registered lifecycle rehire; unchanged employee list; performance indexed MIN | Passed |
| AC15 | Schema derived inclusive enum; API statuses/filter agreement at Cairo midnight; no persisted status | Passed |
| AC16 | Actions no-op, stale/max version and exact version increments; Race edit/delete/terminate and lifecycle | Passed |
| AC17 | Provisioning 13/329 and exact grant/nine essentials; Authorization six route matrix + dual permission; Race fresh revoke/disable/session authority | Passed |
| AC18 | Authorization nested scope/IDOR/CSRF and safe failures; exact API projections and no salary in employee/Me; protected query and fault redaction | Passed |
| AC19 | API four sorts and four filters, inclusive range, pages/clamp/empty, code explicit ID tie-break (unique employee/start disallows tied dates within parent), bounded reads; query input rejection | Passed |
| AC20 | Authorization exact Arabic Select values, order, compound/mixed denial and zero contract reads; Family/Employees booted provider inventory regression | Passed |
| AC21 | Race four methods use independent real MySQL connections and required barriers; Fault native lock timeout and no replay | Passed |
| AC22 | 28/28 candidate DDL; Schema 3/158; Forward 1/80 and all 15 old migration records/schema/rows/photo bytes preserved; repeat no-op | Passed |
| AC23 | Performance 4/8650; six EXPLAIN + ANALYZE shapes x four scales; bounded reads, memory and actual native contention; measurements below, not production SLA | Passed |
| AC24 | Exact implementation head abb010f5b775b39f8cb8b4ed3aca25d8e9caabe5 CI #267 6/6; Foundation 520/69894, Pint461, route cache 52, locked Composer validate/platform/audit; isolated lifecycle 1/130 and 120/120 transport comparison. Documentation-only head CI pending. | Passed |

User-approved V1 termination reason/creator/last-editor scope is verified by actual isolated lifecycle and registered integration: later notes editor/time can replace last editor/time, reason and end date retained; no independent closure actor/time or audit history. All backend functional criteria and the implementation gate at #267 are satisfied; T18/T20 and T23–T31 checked (31/32). AC01–AC24 Passed at the verified implementation head; new reconciliation commit contains documentation only, final delivery requires its own green CI. T32 remains unchecked because it includes explicit user merge approval and post-merge tree verification. PR #26 remains Draft until reconciliation head CI is verified; then present for review and request explicit merge to develop. No production migration/grant/deployment, real data, host SLA, or operational backup/restore authorization. No further runtime edits without evidence.

## CI #268 — native PHP SIGSEGV established; controlled runtime diagnosis (2026-12-01)

Exact documentation-only head `c2a82147cedbb06f0628cdf65c01b61d259502e1`, [CI #268](https://github.com/m-hassan00096/kids-area-api/actions/runs/46646704130) 5/6 successful. Contract job 142639777857 passed schema 3/158, forward 1/80, provisioning 13/329, Actions 4/317, isolated lifecycle 1/130, integration 12/1674, performance 4/8633, Pint461, all five transport modes 120/120. Other four legacy jobs passed. Foundation job [142639777806](https://github.com/m-hassan00096/kids-area-api/actions/runs/46646704130/job/142639777806): all focused steps passed (Authentication 41/1716, Identity 76/1791, Users/Avatar/Select 80/8147, Roles 35/7244); full PHPUnit 517/520 (66141 assertions), final Foundation Pint/route cache not run. Three transport errors: Actions scope/permissions/deletion trace5 DELETE 912.5ms last bootstrapping; performance at 500 employees trace9 GET 888.0ms last bootstrapping; at 10000 employees trace7 GET 910.3ms last handling. All connect_ms=0.1, starttransfer_ms=0, HTTP0/cURL52. Initial server_running=1; later_server_running=0, exit_code=139, term_signal=11 in all three. Native PHP server process SIGSEGV is established for #268, not the exact offending extension/function. No PHP shutdown/fatal logged; no proof of business failure, deadlock, or cause of earlier runs. PHP 8.2.36 with Zend OPcache 8.2.36 loaded; effective caching/JIT settings not measured in that run. Prior #267 acceptance evidence remains historical; current required full regression failed, reopen T31 and block AC24/T32. 30/32 current task checks; AC01–AC23 prior passed evidence retained, AC24 blocked current gate.

User authorized native crash treatment. Candidate adds guarded runner-only core capture for original Foundation full PHPUnit and separate F02 Actions+Performance comparison (same eight test cases/four scales on distinct synthetic fixtures) with child PHP CLI OPcache and JIT disabled. Default profile and original required gates remain; comparison does not substitute for regression. Child verifies config and emits allowlisted settings. Capture only on GitHub-hosted Linux with exact disposable test DB environment; runner-only GDB installed if absent. Private temp directory, 256MiB per-core limit, temporary kernel.core_pattern restored on exit, deliberate standalone no-INI PHP signal self-test, GDB allowlisted native frame function/module/source basename/line, no args/locals/raw dump/artifact. Original test exit retained; unexpected native cores fail even if PHPUnit passed. No production config, schema, application dependencies, business change, test waiver, request replay or timeout increase. A/B is diagnostic, not definitive fix. If core capture fails or symbols are unavailable, record limitation. Review exact-head evidence and frames before targeted repair.

## CI #269 gate restored (2026-12-01)

Exact tested head `707fcd60143958a1c3cc8439c608abd6192be2ae`: 6/6, Foundation 520/69567, Contracts integration 12/1672, performance 4/8648, transport 120/120, disabled profile 8/9079. Both native capture self-tests passed; zero actual cores. T31 checked, AC24 passed at tested head, prior #268 native crash root cause unresolved. See [verification-evidence](verification-evidence.md) for effective settings and limits. New documentation-only head CI and T32 explicit merge/tree verification pending.

## CI #270 gate blocked again (2026-12-01)

Exact tested head `fdaf863852f9ef198d503b7dbfbf85c02722ace0`: dedicated job failed Integration 9/12 and Performance 3/4 with four confirmed child SIGSEGVs; disabled Actions+Performance 8/9080 passed but did not cover Integration. Foundation still running at observation. T31 reopened, AC24 blocked, T32 remains open. See [verification-evidence](verification-evidence.md) for PID/phase diagnostics and the coverage repair. Prior #269 passed evidence preserved. No causal fix or merge claim.

## CI #271 gate restored (2026-12-01)

Exact tested head `4745f8858cec75d7d50206a0c503c2922ab203a8`: 6/6, Foundation 520/69646, original and disabled matched contract profiles 21/21 each, all native capture self-tests passed, zero actual cores, transport 120/120. #270 Foundation passed 520/70080 but its dedicated failures remain. Restore T31/AC24 at #271; T32 remains open. See [verification-evidence](verification-evidence.md). No causal repair proven; final documentation reconciliation CI required, then record its result in PR review without another docs-only rerun.

## CI #272 gate blocked; runtime mitigation candidate (2026-12-01)

Exact head `8ef33b0d21fe3be4729ae2fe2dfd01585c753e52`: Foundation 520/69597 passed, dedicated original Integration 11/1595, Performance 3/8600 failed, matching SIGSEGV cores PIDs5941/6234 (unknown-only stack); disabled 21/21 passed. Current task T31 reopened, AC24 blocked; prior functional evidence retained, current race/performance revalidation required. Explicit disabled child profile for all required CI suites, original-profile experiment opt-in. See [verification-evidence](verification-evidence.md) for reasoning, source, capture limits and unchanged checks. Mitigation not verified until new exact-head green CI; T32 explicit merge/tree verification remains open.

## CI #273 gate restored (2026-12-01)

Exact tested head `ebfe08257c3898ef4a42c4c67612897c330c208d`: all six jobs passed, 520/71831 Foundation, 12/1757 integration, 4/8758 performance, 120/120 transport, all five capture self-tests passed, zero actual cores. Live profile records verify disabled cache/JIT in guarded HTTP processes. Restore T31/AC24; T32 open. See [verification-evidence](verification-evidence.md) for current measurements and limits. Final Markdown reconciliation exact-head CI pending, then PR review and explicit merge approval; no further self-triggering documentation-only commit.

## Final acceptance and verified merge — 2026-12-02 (Africa/Cairo)

[PR #26](https://github.com/m-hassan00096/kids-area-api/pull/26) was explicitly approved by the user and merged into develop at 2026-12-01T22:16:54Z. Exact tested head `11414c635ff8094e13488b8580bfb396716e6c07`, [CI #274](https://github.com/m-hassan00096/kids-area-api/actions/runs/46748290710) completed 6/6 successful. Foundation full PHPUnit 520 tests / 70,969 assertions, Pint461, Composer validation/platform/audit, route-cache and 52 routes passed. Dedicated Contracts schema 3/158, forward 1/80, provisioning 13/329, Actions 4/317, lifecycle 1/130, Integration 12/1782, Performance 4/8768, HTTP Transport 120/120; five native capture self-tests passed and all captured suites had test_exit=0 cores=0 frame_failures=0. 629 observed live HTTP profiles verified disabled cache/JIT. Four other required jobs passed. #273 and #274 both passed under the explicit guarded test-only runtime profile; original-runtime opt-in experiment skipped as designed, earlier native SIGSEGV offending component remains unresolved. No production optimizer compatibility, permanent native repair, or SLA claim.

GitHub confirms PR #26 closed and merged; develop advanced to [`c3488000c9d90c27ef4783d46998a3958274eb8e`](https://github.com/m-hassan00096/kids-area-api/commit/c3488000c9d90c27ef4783d46998a3958274eb8e). Verified first parent previous develop `51b94e6add2f033f824521ffae799f320c0ed1d1`, second parent exact tested head `11414c635ff8094e13488b8580bfb396716e6c07`. Both tested and merged commits have tree `0649245760e61ff285a9845f45dd68b4ecb5f114`; comparison shows zero file differences. All 32 tasks (including T32 explicit approval and post-merge tree check) and all 24 backend ACs have verified evidence. This follow-up Markdown-only reconciliation records the completed feature through the normal PR review flow; it does not re-open the implementation gate or authorize deployment. No production migrations, grants, real data, backup/restore or main merge performed or authorized.

Next roadmap feature: Activities — Groups, Schedules & Class Generation, per backend-architecture and Activities section 12. Review the approved module decisions and unresolved feature-specific details; prepare separate spec/plan/tasks and obtain approval before implementation. Preserve Employees F01/F02 release gates and the private CI diagnostics.
