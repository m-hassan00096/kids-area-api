# F02 — Native verification evidence and final review working record

> Evidence only, not final acceptance or merge authorization. Recorded from exact head `45a2e8aa3a36d843edeaf05ac62b705e6ded5df8`, [CI #263](https://github.com/m-hassan00096/kids-area-api/actions/runs/46530676966). Reconcile against the final exact-head run; no production SLA or release claim.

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
