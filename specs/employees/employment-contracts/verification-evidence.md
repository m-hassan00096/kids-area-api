# F02 — Native verification evidence and final review working record

> Historical evidence and final acceptance record. Latest exact-head CI #274 succeeded; PR #26 merged with verified identical tree. Earlier run evidence below remains historical; see final acceptance section. No production SLA or release claim.

## Executed checks

Environment: PHP 8.2.36, MySQL 8.0.46, InnoDB strict SQL and UTC, Laravel 12.73.0, PHPUnit 11.5.58, Pint 1.30.4. Synthetic guarded fixtures only.

| Evidence | Job / result |
|---|---|
| Candidate DDL | 142243437631: 28/28; old schema/rows preserved |
| Registered schema/model | 3 tests / 158 assertions |
| Populated forward migration | 1 / 80; 15 old migration records, 16 tables, synthetic public/private photos preserved, repeat no-op |
| Provisioning and native concurrency | 13 / 329 |
| Domain actions | 4 / 317 |
| Actual registered routes, permissions, races, faults | 11 / 1517 |
| Performance | 4 / 8625, all four scales |
| Formatting | 459 files passed |
| Family / Employees / Activity / Customer | all four jobs succeeded |
| Foundation | 142243437402: 518 passed, 1 error, 69359 assertions; registered activation/calendar test lost HTTP response, cURL 52, status 0, elapsed 1037.2 ms, PHP test server running |
| Overall | 5/6 jobs passed, full regression gate **not** satisfied |

Runtime inventory: 16 migrations after registered F02, 52 routes, 43 permission definitions, 17 Select providers, nine essential permissions unchanged. Actual DDL: 14 columns, four indexes, three restrictive FKs, six CHECKs. Exact-head final route-cache and full Foundation proof remain pending.

## T31 — measured performance

Five nonoverlapping contracts per employee, 10% linked staff; three samples per case. HTTP wall medians in ms, including middleware and test server. All rows below are from the dedicated successful job, not estimates.

| Employees | Contracts | List contracts | Contract detail | Employee list (100/page) | Employee detail/hireDate | Static selects |
|---:|---:|---:|---:|---:|---:|---:|
| 200 | 1000 | 44.557 | 32.344 | 30.287 | 34.369 | 24.967 |
| 500 | 2500 | 45.64 | 32.341 | 29.981 | 31.152 | 24.46 |
| 2000 | 10000 | 45.265 | 33.462 | 29.862 | 31.56 | 25.027 |
| 10000 | 50000 | 47.961 | 33.672 | 31.332 | 32.516 | 25.339 |

| Write | 200 | 500 | 2000 | 10000 | Transaction median at 10000 | Manager lock span median at 10000 | Total SQL count |
|---|---:|---:|---:|---:|---:|---:|---:|
| create | 66.61 | 68.743 | 80.202 | 131.378 | 102.834 | 102.033 | 78 |
| edit | 68.239 | 72.175 | 79.909 | 134.388 | 106.908 | 106.137 | 78 |
| delete | 66.299 | 65.348 | 71.846 | 100.599 | 73.054 | 72.31 | 78 |
| terminate | 67.74 | 66.667 | 73.018 | 100.201 | 72.57 | 71.805 | 78 |
| replacement | 68.801 | 69.46 | 78.633 | 134.988 | 104.183 | 103.312 | 79 |

| Employees | Second client lock wait range (ms) | Deliberate two-client pair wall range (ms) |
|---:|---:|---:|
| 200 | 30.806–35.835 | 225.192–265.447 |
| 500 | 26.581–36.667 | 225.256–285.863 |
| 2000 | 32.932–41.01 | 245.247–285.57 |
| 10000 | 37.67–50.256 | 305.363–345.812 |

List: 2 domain contract reads, 27 total observed SQL statements; detail: 1, 26; empty/past-page: 1, 26. Employee list: 0 contract reads, 3 employee-domain reads, 15 total; employee detail adds 1 MIN query and has 25 total. Static selects: zero contract/employee domain queries, 15 total. PHP peak allocation for default contract list 4 MiB median; detail 2 MiB; writes at largest scale 6 MiB. These counts include framework/authority/session/activation overhead, not only contract SQL.

### MySQL plans
At 50,000 contracts, count uses covering ref lookup on uq_contracts_employee_start (5 examined rows, 0.00919 ms aggregate actual time); page backward index lookup (5 rows, 0.0478 ms); detail PRIMARY const lookup; active filter uses employee/start range (3 examined rows, 0.0186 ms); MIN(start_date) optimized away; overlap uses employee/start range (4 rows) and tiny ID sort (0.0265 ms). Same index/access choices at all four scales. EXPLAIN ANALYZE shapes are equivalent test SQL; separate actual HTTP measurements prove query counts. No additional end-date/status/version index justified by these fixtures. A skewed employee with unusually long history or higher write concurrency is outside this five-contract benchmark.

Manager lock is deliberately global for sensitive writes; median create lock span rises 37.853 → 102.033 ms from 200 to 10,000 employees. The contract reads stay bounded; investigate shared authority/viability scans if real write contention grows. Do not relax locks, add caches or claim throughput/SLA on three samples or two clients. No production index or architecture change.

## Acceptance traceability — evidence candidate, not final sign-off

Suite names below refer to actual tests at the recorded head. A targeted successful job is evidence, not authorization to skip the full regression gate. The official spec/tasks AC state stays Not Run pending final mapping and review.

| AC | Relevant test evidence / residual scope |
|---|---|
| AC01 | Actions input/compensation, API projections, schema |
| AC02 | 28 native DDL cases and Actions strict input |
| AC03 | Schema dates and one-day boundary, Actions dates, API Cairo boundary |
| AC04 | Actions historical/future creation and backdated replacement rejection |
| AC05 | Actions overlap and Race overlapping creation/renewal |
| AC06 | Actions confirmation/version and dual permission; API mutation; Race renewal |
| AC07 | Actions after-closure insert fault; actual route Fault rollback and unknown commit |
| AC08 | Actions/API future edits, inactive notes-only, overlap |
| AC09 | Actions/API started terms rejection and notes-only |
| AC10 | Actions active termination, strict shortening, backdate/extension rejection |
| AC11 | Actions/API upcoming deletion, retained predecessor and no reopen |
| AC12 | Schema restrictive FK, Actions guard/activation, Race employee delete |
| AC13 | Actions inactive restrictions, API independence, Race employee stop; F01 account regression |
| AC14 | API null/future/earliest hireDate and unchanged list, Performance |
| AC15 | Schema inclusive enum statuses; API Cairo midnight and matching filters |
| AC16 | Actions no-op, stale/max version; Race edit/delete/terminate |
| AC17 | Provisioning exact grants/nine essentials; Authorization matrix and Race revoke/disable |
| AC18 | Authorization nested scope/transport/private data, explicit API projections |
| AC19 | API filters/sorts/pagination and Performance bounded reads |
| AC20 | Authorization exact selects/mixed denial; Family/Employees registry regression |
| AC21 | Race all four methods, actual two independent SQL connections/barriers |
| AC22 | Native schema/model, populated forward migration and preflight cases |
| AC23 | All four measured scales and plans above; no extra index recommended |
| AC24 | **Blocked**: Foundation HTTP error despite dedicated suite green; fresh exact-head full regression, route cache, Composer and final review required |

## Termination provenance — scope review

The approved written F02 specification excludes audit/change history and actor/timestamp projection; TP03 explicitly says actor columns track creation/last editor only, and TP04 sets reason/last actor on closure. Current create/replacement and termination actions implement this. Independent termination actor/time are not stored; a later authorized notes edit changes last editor/time, while termination reason remains. This is a real limitation, not a durable history or audit claim. Recommendation for V1: preserve the approved written scope; if independent closure metadata is desired it is a separately reviewed change to schema, actions and tests (not an audit table). Do not silently add it or claim the independent provenance exists. T18/T20 functional evidence passed; record the scope decision in final review before acceptance.

## Follow-up for synthetic transport

The prior authorization transport interruption in #262 did not recur in the dedicated #263 job; Foundation instead failed a different API calendar/activation case with cURL 52 / no response. Exact cause not established. Keep each failure visible. Candidate test-only direct loopback HTTP/1.1 fresh connections, disable inherited proxy/reuse, and numeric trace stages before/after kernel and response send. No automatic HTTP retry, assertion weakening, runtime change, or deletion of the previously failed case. Fresh exact-head CI required. All approval/production gates remain.

## CI #264 and scope decision

CI #264 at `9f3fc7c6b979b8adf7e4e07a54f789944338e622`, contract job 142255780262: API, authorization, faults and three of four race cases passed (10/11, 1,840 assertions). Employee delete/stop versus contract creation failed at generic first-barrier timeout, no exact subcase/result captured. Performance passed all four scales again (4/8,625); Pint459; previous schema/provision/actions passed. Foundation still running at review. Test-only candidate: continually drain child pipes during synchronous/multi HTTP, remove pending/handle callback reference cycle, fail immediately on actual transfer error or premature completion before a required native barrier with safe numeric trace/phase and fixed race case labels. Keep timeout, independent SQL connections and all lock/business assertions, no retry or waived failure. Add direct registered-route lifecycle test linking account to employee with contract, termination while account active, employee stop/login disable without terms change, rehire/earliest hireDate, explicit account re-enable and expired notes by different authorized editor preserving reason/end/creator. User agreed to proceed with written V1 creator/last-editor+reason semantics (no independent termination provenance fields); record canonical scope clarification, not final merge authorization. All new evidence must pass exact-head CI. No runtime/schema or dependency changes.

This supplements the #263 measurements; it is not a replacement for exact-head full regression. AC13/AC14/AC09/AC10 evidence will include the additional lifecycle test only after actual success. The user's current confirmation resolves the written-scope provenance decision, not the remaining test gate or final merge.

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

## CI #269 — verified native diagnostic gate, no crash reproduced (2026-12-01)

Exact tested head `707fcd60143958a1c3cc8439c608abd6192be2ae`, [CI #269](https://github.com/m-hassan00096/kids-area-api/actions/runs/46653016023) completed **6/6 successful**. Foundation [job 142661937237](https://github.com/m-hassan00096/kids-area-api/actions/runs/46653016023/job/142661937237): full PHPUnit 520/69567; Pint461, Composer validation/platform/audit and cached/uncached 52 routes passed. Contracts [job 142661937183](https://github.com/m-hassan00096/kids-area-api/actions/runs/46653016023/job/142661937183): DDL/schema/model 3/158, forward 1/80, provisioning 13/329, Actions 4/317, isolated lifecycle 1/130, integration 12/1672, four-scale performance 4/8648, Pint461, transport isolation 120/120. Separate disabled OPcache/JIT Actions+Performance 8/9079, all four scales completed. Both native-capture wrappers verified their deliberate no-INI self-test: debugger_status=0, self_test=passed, then actual NATIVE_CRASH_RESULT test_exit=0 cores=0 frame_failures=0. The self-test frames (sleep/libc/Zend) establish capture capability only, not the cause of the earlier crash. No actual SIGSEGV/cURL52 observed in these jobs. Default child runtime profile reported 367 times: opcache_loaded=1 enable=1 enable_cli=0 jit_buffer_bytes=268435456 jit_mode=1235. Disabled profile reported 12 times: opcache_loaded=1 enable=0 enable_cli=0 jit_buffer_bytes=0 jit_mode=disable. Configuration is not proof of active JIT. OPcache CLI was already disabled in the observed original profile; extension loaded in both profiles. Both profiles passed, so no causal attribution or permanent fix established. Earlier #268 SIGSEGV evidence remains valid; exact native offending component unresolved. Do not weaken gates or permanently disable extensions/configure production without evidence. Preserve bounded private core capture, PID correlation and diagnostic comparison. No further speculative runtime edits. Business code/schema/dependencies unchanged from #267; verified 16 migrations/52 routes/43 permissions/17 providers/nine essentials unchanged. Prior AC mappings retained; T31 restored and AC24 passed on #269 exact tested head. Current documentation-only reconciliation must itself pass fresh CI. T32 remains unchecked until explicit user merge authorization and verified resulting develop tree. No production release/backup/restore/SLA claim. If a crash recurs, inspect actual_php native frames correlated to PID; investigate exact component before repair, no automatic replay.

## CI #270 — recurrent native crash; close the capture coverage gap (2026-12-01)

Exact documentation-only head `fdaf863852f9ef198d503b7dbfbf85c02722ace0`, [CI #270](https://github.com/m-hassan00096/kids-area-api/actions/runs/46660800933). At observation, Employment Contracts [job 142689480563](https://github.com/m-hassan00096/kids-area-api/actions/runs/46660800933/job/142689480563) completed failure; Activity, Customer, Family and Employees passed, Foundation 142689480474 still running. Final full-regression status was not yet available. Original contract schema 3/158, forward 1/80, provisioning 13/329, Actions 4/317, isolated lifecycle 1/130 and Pint passed. Integration 9/12 (1509 assertions), Performance 3/4 (6559 assertions; scale 10000 failed), all transport isolation requests 120/120. Disabled OPcache/JIT comparison of Actions+Performance passed 8/9080, all scales; self_test=passed, actual test_exit=0 cores=0 frame_failures=0.

Four original-profile requests returned HTTP0/cURL52, connect_ms=0.1, starttransfer_ms=0, then later_server_running=0, exit_code=139, term_signal=11. API registered mutations/replacement/inactive/no reopen: PID5135 POST trace4, 1225.4ms last handling. Authorization real nested scope/transport/select/privacy: PID5398 GET trace4, 1190.9ms last bootstrapping. Fault native lock timeout/post-commit restore: PID5528 POST trace5, 1191.3ms last handling. Performance 10000: PID6019 GET trace5, 1199.3ms last bootstrapping. Original child profile on all four: opcache_loaded=1 enable=1 enable_cli=0 jit_buffer_bytes=268435456 jit_mode=1235. No capture wrapper around these original dedicated Integration/Performance steps in this run, so no actual native frames for these four crashes. This is a diagnostic coverage gap, not evidence of a cause. The successful disabled comparison did not include Integration, and even the Performance sample alone cannot establish causal attribution to OPcache/JIT. Native failure confirmed, offending component still unknown.

Continue previously authorized native diagnosis. Reuse the #269 verified private core wrapper for original-profile Actions, isolated lifecycle, Integration and Performance as distinct mandatory steps, with effective profile logging. Extend disabled-profile comparison to exactly the same four filters (4+1+12+4 test cases, including intentional separate lifecycle execution), in fresh PHP processes and guarded disposable fixtures. Each comparison group has its own native capture/self-test, recorded profile, original exit status and distinct log; attempt all groups, fail comparison if any fails or lacks required verified profile/result. Require all four performance scales, EXPLAIN and contention markers in both profiles. Original gates, filters, assertions, fixture safety, timeouts, no-replay policy, private bounded core handling and six jobs retained. No permanent PHP/OPcache configuration changes, business code, schema, dependencies, or live operations. Capture actual crashes if reproduced; if missing core or symbols, state limitation rather than infer cause. Previous green #269 is retained as historical evidence, but #270 dedicated gate failed: reopen T31, AC24 blocked and T32 remains open (30/32 tasks; AC01–AC23 prior passed evidence retained). No merge until exact new head and all checks are green and explicit approval. Do not erase #270 or cancel its ongoing Foundation job.

## CI #271 — matched native profiles and full regression passed (2026-12-01)

Exact tested head `4745f8858cec75d7d50206a0c503c2922ab203a8`, [CI #271](https://github.com/m-hassan00096/kids-area-api/actions/runs/46662280522) completed **6/6 successful**. Foundation [job 142694795064](https://github.com/m-hassan00096/kids-area-api/actions/runs/46662280522/job/142694795064): 520/69646 full regression, Pint461, Composer/platform/audit and cached/uncached 52 routes passed. Contracts [job 142694794975](https://github.com/m-hassan00096/kids-area-api/actions/runs/46662280522/job/142694794975): schema 3/158, forward 1/80, provisioning 13/329, original Actions 4/317, isolated lifecycle 1/130, integration 12/1675, four-scale performance 4/8652, Pint461, transport 120/120. Identical disabled-profile groups: Actions 4/317, isolated lifecycle 1/130, integration 12/1789, performance 4/8774, all 21 cases including separate lifecycle execution, all four scales. All nine wrapped executions (Foundation plus eight contract groups) had successful capture self-tests and actual test_exit=0 cores=0 frame_failures=0. Recorded original profile 367 Foundation + 34 Contracts child profiles: OPcache loaded, enable=1, enable_cli=0, JIT buffer configured 256MiB; disabled 34 Contracts child profiles: loaded, enable=0, enable_cli=0, JIT buffer=0, jit_mode=disable. No actual crash or cURL52 in #271, no actual native failure frames. Earlier #270 Foundation ultimately passed 520/70080, Pint461, routes52 and capture self-test, zero cores; #270 dedicated failures and overall failed gate remain historical. No attribution to OPcache/JIT or proof of permanent repair; earlier SIGSEGV offending component unresolved. Retain mandatory diagnostics and failures, no speculative runtime change. Both #271 comparison profiles passed same cases, not a causal experiment with reproduced failure. Business code/schema/dependencies unchanged from previously verified implementation; #271 change limited to CI and docs. T31 restored, AC24 passed at exact tested #271 head, 31/32 tasks and all 24 backend ACs verified there. This commit corrects blocked documentation, requires its own exact-head green CI. On success, record final gate in PR review rather than create another self-triggering documentation-only commit. T32 remains open until explicit merge approval and resulting develop-tree verification. No merge, production data/operation, deployment, or stability/SLA guarantee.

## CI #272 — recurrent native crash; explicit guarded CI runtime mitigation (2026-12-01)

Exact documentation head `8ef33b0d21fe3be4729ae2fe2dfd01585c753e52`, [CI #272](https://github.com/m-hassan00096/kids-area-api/actions/runs/46666250604) completed **5/6 successful**. Foundation [142708866278](https://github.com/m-hassan00096/kids-area-api/actions/runs/46666250604/job/142708866278) passed 520/69597, Pint461, native self-test and zero actual cores; other four legacy jobs passed. Dedicated Contracts [142708866631](https://github.com/m-hassan00096/kids-area-api/actions/runs/46666250604/job/142708866631) passed schema 3/158, forward 1/80, provisioning 13/329, Actions 4/317, isolated lifecycle 1/130, transport 120/120, Pint461. Original-profile Integration 11/12 (1595 assertions), Performance 3/4 (8600 assertions, 500 employee scale failed). Race stale edit/delete/terminate: PID5941 DELETE trace4, 342.9ms, connect20.3ms, zero start-transfer, last bootstrapping; performance contention: PID6234 PUT trace5, 351.0ms, connect20.3ms, zero start-transfer, last handling. Both HTTP0/cURL52, process still reported running during bounded observation, but private core capture confirmed matching PID and signal11 in both groups. GDB returned status0 with only index0 function=unknown module=unknown_or_main source=unknown line=0. Actual core captures now prove native crash and correlate to failed request; no usable symbolized stack or specific failing component. Previous frame_failures=0 counted unknown-only output as success; correct this diagnostic classification. Whether core size limit caused incomplete unwind is unproven. Disabled matched groups all passed: Actions 4/317, lifecycle 1/130, integration 12/1749, performance 4/8724; all four scales, zero actual cores. Original/disabled child profiles each recorded 34 times. Across #269–#272, disabled comparison executed 8+8+21+21=58 case executions with no observed native crashes; original profile had repeated failures (#270, #272), and earlier #268 confirmed native failures. This is evidence for a test-environment mitigation, not definitive causal isolation of JIT versus cache versus another native component.

PHP 8.2 upstream [ZendAccelerator.c, accel_find_sapi](https://github.com/php/php-src/blob/PHP-8.2/ext/opcache/ZendAccelerator.c) includes cli-server in supported SAPIs independently of opcache.enable_cli, which only additionally enables cli/phpdbg. [PHP OPcache configuration](https://www.php.net/manual/en/opcache.configuration.php) documents opcache.enable and JIT settings. Thus enable_cli=0 alone does not guarantee cache disabled for php -S. This source is the public PHP 8.2 branch, not a symbolized stack of the installed 8.2.36 binary. Explicitly select the previously tested disabled profile for the guarded HTTP child processes across all six CI jobs: opcache.enable=0, enable_cli=0, jit=disable, jit_buffer_size=0. Inspect actual opcache_get_status(false) booleans for active cache/JIT and fail closed on mismatches, without logging scripts or payloads. Existing six jobs, registered routes, all 520 regression cases, same 21 dedicated case executions, MySQL locks/races/faults, data and all assertions, thresholds, security, lint/Composer/route-cache gates remain required. No retry, continue-on-error or accepted failing required test. The extra original-profile experiment (formerly mandatory as part of the diagnostic comparison) is explicitly separated as an opt-in workflow_dispatch input compare_original_http_runtime; runs identical four groups under original profile with capture, retains any selected experiment's failures. This is a conscious test-profile/gating decision to avoid making a known unstable optional optimizer configuration a prerequisite for business verification, not a claim of fixing PHP or production compatibility. Required tests now exercise the disabled profile once, rather than compare both profiles on every PR. Retain private native capture; raise bounded per-core cap from 256 to 768 MiB for diagnostic headroom, report core size/possible truncation/recognizable frames, mark unknown-only frames inadequate. Never upload raw dumps, restore runner core_pattern and clean private files. No application/production PHP config, dependencies, migrations, business behavior or permissions changed. Exact new-head CI must establish the mitigation across all six jobs, including legacy suites; if any crash persists, inspect real native evidence instead of claiming resolution. Reopen T31/AC24, 30/32 tasks, earlier AC01–AC23 functional evidence retained but current race/performance revalidation pending. T32 requires green exact head and explicit merge approval. No production or merge operation authorized.

## CI #273 — guarded test-runtime mitigation verified (2026-12-01)

Exact tested head `ebfe08257c3898ef4a42c4c67612897c330c208d`, [CI #273](https://github.com/m-hassan00096/kids-area-api/actions/runs/46739016144) **6/6 successful**. Foundation [142970684446](https://github.com/m-hassan00096/kids-area-api/actions/runs/46739016144/job/142970684446): all focused gates, full PHPUnit 520/71831, Pint461, Composer validate/platform/audit (no reported advisories), module/scope and cached/uncached 52 routes passed. Dedicated Contracts [142970684566](https://github.com/m-hassan00096/kids-area-api/actions/runs/46739016144/job/142970684566): schema 3/158, forward 1/80, provisioning 13/329, Actions 4/317, isolated lifecycle 1/130, integration 12/1757, performance 4/8758, Pint461, all five transport modes 120/120. Activity, Employees, Family and Customer jobs passed. Five private native capture self-tests passed with recognizable frames and no possible truncation; each required captured suite ended test_exit=0 cores=0 frame_failures=0. No cURL52 or SIGSEGV in Foundation or Contracts. Original profile diagnostic correctly skipped because this is a normal PR run, not explicit dispatch. All required cases retained; no automatic retry or ignored failed required test.

The guarded HTTP profile was observed in 593 Foundation and 36 Contracts runtime records (629 total): opcache_loaded=1, enable=0, enable_cli=0, jit_buffer_bytes=0, jit_mode=disable, cache_active=0, jit_enabled=0, jit_on=0. Three additional not_observed records correspond to bare PHP transport modes that do not execute the Laravel router profile report; all three passed 24/24. Current comparison to #272 changes CI and test helpers only; runtime business/schema/dependencies unchanged. Existing inventory remains 16 migrations, 52 routes, 43 permission definitions, 17 select providers, nine essentials; prior source and schema evidence retained. This verifies the selected test-only mitigation on this exact run, not a native root-cause repair, production optimizer compatibility or proof of permanent stability. Prior #268/#270/#272 failure evidence and private capture retained; original runtime diagnostic remains explicitly opt-in and any selected failed experiment fails its run. No production settings or business code changes.

### Current performance observations under the selected unoptimized HTTP test profile

Median HTTP wall time (ms), three samples per case, five contracts per employee, 13 read cases and five write cases per scale. Four groups of six EXPLAIN/ANALYZE shapes and actual contention markers completed, with existing query/memory/lock assertions retained. Different PHP accelerator profile changes timings; do not compare these directly as a production regression or SLA. No index or lock change justified solely by this runtime mitigation.

| Employees | Contracts | List | Detail | Employee list | Employee detail hireDate | Static selects |
|---:|---:|---:|---:|---:|---:|---:|
| 200 | 1000 | 129.067 | 115.396 | 116.388 | 112.400 | 109.195 |
| 500 | 2500 | 124.542 | 118.675 | 129.338 | 118.643 | 112.524 |
| 2000 | 10000 | 130.048 | 123.571 | 123.221 | 115.769 | 112.892 |
| 10000 | 50000 | 141.539 | 144.199 | 179.094 | 114.951 | 108.185 |

| Write | 200 | 500 | 2000 | 10000 | 10000 lock median | 10000 tx median | SQL count at 10000 |
|---|---:|---:|---:|---:|---:|---:|---:|
| create | 155.636 | 154.841 | 166.479 | 200.770 | 82.689 | 83.848 | 78 |
| edit | 149.609 | 162.446 | 168.708 | 205.608 | 84.675 | 85.953 | 78 |
| delete | 143.088 | 158.624 | 187.896 | 179.882 | 59.775 | 61.113 | 78 |
| terminate | 149.835 | 157.034 | 164.974 | 176.733 | 59.178 | 60.411 | 78 |
| replacement | 160.309 | 161.304 | 170.083 | 203.390 | 82.719 | 83.930 | 79 |

| Employees | Second lock wait range (ms) | Pair wall range (ms) |
|---:|---:|---:|
| 200 | 26.611–142.132 | 366.920–528.558 |
| 500 | 27.733–240.550 | 387.306–588.726 |
| 2000 | 25.682–116.124 | 387.079–488.665 |
| 10000 | 35.161–41.474 | 447.663–448.334 |

T31 restored and AC24 Passed on exact #273 head; all prior functional evidence and current full required verification support 31/32 tasks and 24/24 backend ACs at that tested head. This reconciliation changes Markdown only and requires exact-head CI; do not start another documentation-only loop merely to record its own successful result. On green reconciliation head, record its exact run in PR review and present for explicit merge approval. T32 remains open until authorized merge to develop and merged-tree verification. No deployment, production access, live migrations/grants or operational backup/restore authorization.

## Final acceptance and verified merge — 2026-12-02 (Africa/Cairo)

[PR #26](https://github.com/m-hassan00096/kids-area-api/pull/26) was explicitly approved by the user and merged into develop at 2026-12-01T22:16:54Z. Exact tested head `11414c635ff8094e13488b8580bfb396716e6c07`, [CI #274](https://github.com/m-hassan00096/kids-area-api/actions/runs/46748290710) completed 6/6 successful. Foundation full PHPUnit 520 tests / 70,969 assertions, Pint461, Composer validation/platform/audit, route-cache and 52 routes passed. Dedicated Contracts schema 3/158, forward 1/80, provisioning 13/329, Actions 4/317, lifecycle 1/130, Integration 12/1782, Performance 4/8768, HTTP Transport 120/120; five native capture self-tests passed and all captured suites had test_exit=0 cores=0 frame_failures=0. 629 observed live HTTP profiles verified disabled cache/JIT. Four other required jobs passed. #273 and #274 both passed under the explicit guarded test-only runtime profile; original-runtime opt-in experiment skipped as designed, earlier native SIGSEGV offending component remains unresolved. No production optimizer compatibility, permanent native repair, or SLA claim.

GitHub confirms PR #26 closed and merged; develop advanced to [`c3488000c9d90c27ef4783d46998a3958274eb8e`](https://github.com/m-hassan00096/kids-area-api/commit/c3488000c9d90c27ef4783d46998a3958274eb8e). Verified first parent previous develop `51b94e6add2f033f824521ffae799f320c0ed1d1`, second parent exact tested head `11414c635ff8094e13488b8580bfb396716e6c07`. Both tested and merged commits have tree `0649245760e61ff285a9845f45dd68b4ecb5f114`; comparison shows zero file differences. All 32 tasks (including T32 explicit approval and post-merge tree check) and all 24 backend ACs have verified evidence. This follow-up Markdown-only reconciliation records the completed feature through the normal PR review flow; it does not re-open the implementation gate or authorize deployment. No production migrations, grants, real data, backup/restore or main merge performed or authorized.

Next roadmap feature: Activities — Groups, Schedules & Class Generation, per backend-architecture and Activities section 12. Review the approved module decisions and unresolved feature-specific details; prepare separate spec/plan/tasks and obtain approval before implementation. Preserve Employees F01/F02 release gates and the private CI diagnostics.
