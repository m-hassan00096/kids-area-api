# People F02 — Children & Guardians Management: Implementation Tasks

> Status: T01–T24 verified (24/41, 58.5%). T25–T30 implementation on feature branch; exact-head CI pending. AC08 Passed; other ACs Not Run. No merge or live operations.
> Sources: [spec](spec.md), [technical plan](plan.md), [People reference](../../../docs/03-modules/people.md), [workflow](../../../docs/02-standards/ai-workflow-rules.md), [handoff](../../../docs/00-overview/kids-area-conversation-handoff.md).
> Verified baseline: develop `2a95f7ccae3699a776ca4ad6aaa6177efdef81ec`, merged F01 PR #19; prior CI [46184021660](https://github.com/m-hassan00096/kids-area-api/actions/runs/46184021660) passed on identical reviewed F01 tree (293 tests / 23,124 assertions, Pint 257, 27 route entries). Current docs PR [#20](https://github.com/m-hassan00096/kids-area-api/pull/20), plan commit `699912ed3f0102df813a46a1e5128429ff63f758`. Prior results are F01/baseline evidence only, not F02.
> Implementation branch: feature/people-children-guardians-management from verified merged documentation commit 4ab04873d2df08970e863b3b06cee132517646f2. User separately authorized implementation. Draft implementation PR opened after first commit.

## 1. Execution rules and scope

- Work in dependency order; tasks are small independently reviewable units within one feature branch, not separate PRs per task. Check a task only after actual applicable verification; authored code, queued CI, verified CI and merge are distinct. Record exact evidence and blockers, not predictions.
- No destructive/protected environment operation without specific separate approval. Only existing dedicated guarded CI fixture may reset: APP_ENV=testing, GITHUB_ACTIONS=true, DB_URL empty, exact 127.0.0.1:3306, kids_area_test, kids_area_ci, actual MySQL 8/InnoDB and server account/database checked. No production data, credentials, live migration or grant execution, no real child/staff personal data.
- Keep Laravel 12/PHP8.2 and installed dependencies, single location, stateful Sanctum, one People module; two tables, four int enums, seven Actions, ten routes, nine capabilities, five providers. No frontend, new packages, guardian standalone create/index/show/delete, separate photo writes, children selector, generic audit, idempotency table, background cleanup, subscription/attendance/finance implementation.
- Keep prior Customer/Activities/Identity and Core contracts; historical migrations/fixtures intact. No blind retry on unknown commit. Recheck live authorization inside mutations; safe primary read and private file ownership. No private data/bindings/file paths in logs. Guard test-only instrumentation; never weaken privacy to measure queries.
- Plan section 12 choices (strict date range, blank multipart vs JSON, leap-day age, detail snapshot/cache privacy, external stale-source failure) are included as reviewed plan assumptions. If actual evidence contradicts them or requires changed behavior, record blocker and return for review rather than silently revise. MySQL collation is a mandatory evidence gate, not a claimed result.
- Hosting-managed daily coherent DB/private-file backup and recovery remain release prerequisites; actual hosting verification or destructive cleanup is a separately authorized operation. Future business dependency checks are owned by real future modules, not mocked extra tables.

## 2. Ordered implementation tasks

### Phase A — Review, documentation gate and baseline (T01–T03)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [x] T01 | — | Verify PR #20 and exact current develop/head; review spec, plan including section 12 and all tasks/AC traceability. Written plan approved in conversation ("تمام كمل"); task list remains for review. Inspect exact documentation-head CI and docs-only diff, distinguish baseline checks from F02. Resolve review discrepancies before merge. |
| [x] T02 | T01 | Obtain explicit documentation merge approval, verify reviewed head/base and green required existing CI, merge only PR #20 into develop and confirm resulting tree/HEAD. Obtain separate implementation authorization; create feature/people-children-guardians-management from that verified develop, one implementation branch/PR. Do not infer either authorization from document review. |
| [x] T03 | T02 | Inventory locked Laravel/PHP/nwidart/Spatie versions, actual module/routes/migrations/permissions/markers/providers and test consumers. Confirm existing 11 migrations, 27 route entries, 18 definitions, six providers and historical fixtures. Verify disposable DB guards and actual MySQL/GD/fileinfo environment; preserve composer.lock, existing schema and scope. |

### Phase B — Database preflight, migrations and models (T04–T07)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [x] T04 | T03 | Write guarded family-catalogue-preflight.php and isolated CI preflight step; test exact candidate DDL on real MySQL 8.0.16+ strict UTC/InnoDB, named CHECK/FK/UNIQUE, ASCII phone/leading zeros, nullable photo reference, invalid enums/notes/date and direct SQL. Record actual SHOW CREATE, collation and literal LIKE matrix (Arabic/English variants, case/diacritics/space, %, _, !, comma), compare actual uniqueness. Stop affected DDL if behavior differs from reviewed equality/constraint contract; do not silently weaken it. Verify controlled fixture cleanup. |
| [x] T05 | T04 | Author exactly two forward-only migrations, proposed 000012 guardians then 000013 children, after checking actual latest suffix. Use reviewed DDL incl restrictive FK, unique phone, guardian_id/name and nullable photo_path; no extra indexes/table/grant DML, no destructive automatic down. Handle independent DDL commits and safe forward recovery. Actual guarded migration and metadata assertions. |
| [x] T06 | T05 | Implement four integer-backed enums, explicit case/value/Arabic label mapping, Child/Guardian models and relationships; ACTIVE defaults, casts and immutable date; nullable relationship, safe ordinary fillable fields, explicit server-managed FK/status/photo. No extra columns, soft deletes or stored age. FamilySchemaTest verifies exact types, defaults, FKs, uniqueness including inactive, null keys, constraints/casts, Customer.mobile unchanged. |
| [x] T07 | T05,T06 | FamilyForwardMigrationTest from exact populated 11-migration/18-definition/two-marker baseline. Compare all existing schemas/rows/pivots/sessions/throttles/customer/activity records and synthetic avatar references; backup round trip, exactly two empty new tables/two ledger entries, repeat migrate no-op. No seed/grant during migration. Preserve historical Activity and Customer fixtures and previously applied migrations. |

### Phase C — Permissions, grants and Identity integration (T08–T12)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [x] T08 | T06 | Create FamilyPermissions nine exact keys/aliases; integrate PermissionCatalogue from 18 to 27 exact binary web membership, six essentials unchanged. Verify no duplicate keys, direct grants, role-name bypass or unauthorized new capability. Preserve old definitions and aliases. |
| [x] T09 | T08 | Implement Identity-owned FamilyCatalogueGrants, reuse existing marker table with people.children_guardians.v1, require both prior markers, validated active permanent roles/catalogue and manager mutex. Native additive role grants only, 9/5 defaults, exact old union new grants, marker last. Fresh SeedIdentityCatalogueAction sequence Activity -> Customer -> Family in same DML transaction (manager may already hold all 27); existing routine seed definitions only. |
| [x] T10 | T09 | Implement ProvisionFamilyCatalogueAction/Command and console-only registration in IdentityServiceProvider. identity:provision-family-catalogue --confirm-reviewed-upgrade, reviewed existing schema/definitions and quiesced traffic; exact prerequisites, one-time no-op completed marker, finite timeout/outer transaction/outcome and cache invalidation discipline, safe output. No actual environment command. |
| [x] T11 | T09,T10 | Adapt BootstrapManagerAction's existing completed-marker prerequisites to require Family marker and all current keys on a genuine fresh install; preserve founding-account ID, empty-user guard, no implicit provisioning. Audit live catalogue, test and fixture consumers, update current expectations only; historical fixture definitions/markers remain exact. Verify old bootstrap security and six essentials. |
| [x] T12 | T11 | FamilyProvisioningTest and Identity/Activity/Customer grant regression: fresh 27/three markers; upgrade from 18 preserves pivots/aliases/custom roles/IDs, exact 9/5 additions; prior marker and confirmation missing, malformed catalogue, failed grant/marker, concurrent calls, rerun after revocations, routine seed no regrant, commit/cache faults. Verify actual DB state and no unauthorized changes. |

### Phase D — Transport, inputs and mutation boundary (T13–T16)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [x] T13 | T06 | Implement ChildInput/GuardianInput and write FormRequests from plan section 4/12: UTF-8 and length, exactly one non-null Guardian selector, nested allowlist, ASCII string phone, actual JSON ints/bools, strict calendar date 1000-01-01..Egypt today, optional text/null/full PUT semantics, reject JSON empty date/relationship, allow normalized multipart empty optional date/relationship. Canonical types reused at Action entry, no existence/uniqueness precheck as final authority. Malformed JSON 400; invalid shape/value 422. |
| [x] T14 | T08,T13 | RequireFamilyCapability and NormalizeChildrenInput; extend FirstPartyCors and bootstrap owned trim/null exclusions narrowly. Native multipart POST create and POST _method=PUT only exact children/{id} ordinary update, no physical POST alias; existing Identity override intact. Verify native uploaded file metadata, arrays/unknown keys/parts rejected where observable, canonical IDs bounded PHP_INT_MAX, no query/header/JSON overrides, no preauth domain lookup, native session/CSRF and exact capability. Do not promise detecting duplicate raw keys lost by parser. |
| [x] T15 | T14 | Implement FamilyMutation with IdentityMutex + CurrentStaffMutation, exact seven permissions, fresh original actor/session before domain writes, same primary outer transaction one attempt, five-second lock wait capture/restore or disconnect, outcome proof and invalid-session retirement after rollback. FamilyConstraintErrors maps only exact known default-connection named 1062 after proven rollback, others safe. Register family_outcome safe report key and localized errors; tests verify native mappings, 1205/1213/uncertain 503 and no blind replay. |
| [x] T16 | T15 | Implement ResolveGuardian inside caller transaction: mutually exclusive active existing PK locked or explicit new active insert, no match-by-phone or implicit mutation; required fields validated, duplicate incl inactive safe 409. For reassignment participate in ordered existing Guardian lock protocol; no independent transaction. Test active/inactive/missing/duplicate and atomic rollback. |

### Phase E — Private photo infrastructure and domain Actions (T17–T24)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [x] T17 | T06,T14 | Extract neutral Core image format/normalizer/value into app/Services/Images, compatible existing Avatar wrappers. GD static JPEG/PNG/WebP, bounded <=2 MiB read and axes <=2048/area, structure/MIME/header/decode agreement, <=512 resize, exact quality/compression, output validation and metadata stripping; existing avatar field errors vs photo errors. Run all existing Avatar infrastructure/HTTP regression after refactor, no dependency change or cross-module authority. |
| [x] T18 | T17 | Add private people-child-photos disk and ChildPhotoStorage. Random immutable 32-hex safe key, validated extension/parent/root isolation, private 0700/0600, exclusive create, write/flush/read-back/close verify, bounded read, reject unsafe paths/symlinks/nonregular/collision. Test native filesystem, key/path isolation incl Identity disk and no public serve. |
| [x] T19 | T15,T18 | ChildPhotoLifecycle: stage before transaction after admission, old key captured under lock, acknowledged commit cleans unreferenced old; confirmed rollback cleans unreferenced own candidate; unknown retains both. Primary reference check using unique photo_path, fail closed on lookup/cleanup failure, warning only, no key reuse or sweep. Test known/unknown outcomes, partial stage and cleanup failures, crash/orphan recovery documentation and synthetic backup/reference consistency. |
| [x] T20 | T16,T19 | CreateChildAction: existing active Guardian locked or new Guardian atomically inserted; child ACTIVE, explicit fields/FK/photo key; storage failure no writes, duplicate child/phone rollback entire operation. 201 data: []; no new Guardian orphan; verify actual DML and photo outcome. |
| [x] T21 | T15,T19 | UpdateChildAction: lock target Child, full ordinary replacement only, preserve guardian/status, optional relationship correction; photo absent/JSON null keep, new replace, removePhoto true clears, conflict invalid. Last authorized committed ordinary write wins; capture old key under lock. Verify inactive current Guardian ordinary edit, null/omission and no status/FK injection. |
| [x] T22 | T15,T19 | DeleteChildAction: lock actual Child, delete only unused child, retain Guardian even when last; cleanup referenced photo after known commit. No standalone Guardian delete or invented dependencies; current FK restrictive design and owner obligation for real downstream FK/guard/tests. ChangeChildStatusAction independent status, no cascade, same-state no-op; verify DB effects. |
| [x] T23 | T16,T15 | ChangeChildGuardianAction: primary source read after fresh authority, existing source/destination Guardians ascending ID locks then Child PK lock/recheck; new target inserted in same transaction; verify active destination and uniqueness; same active target relationship-only/no-op, inactive rejected, stale external source change safe 503/no retry. Preserve identity/status/photo/other fields, old Guardian and future historical obligations; no partial writes. |
| [x] T24 | T15 | UpdateGuardianAction and ChangeGuardianStatusAction: lock Guardian PK, full contact replace only, exact phone conflict/same own accepted, independent state/reactivation/no-op, no child cascade or copied contact updates. Verify sibling projection changes via relationship, inactive behavior and new-association blocking. |

### Phase F — Read queries, HTTP contract, selects and privacy (T25–T30)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [ ] T25 | T06,T14 | IndexChildRequest typed criteria and ChildrenIndexQuery: only allowed filters/sorts; grouped literal search EXISTS with bound ESCAPE ! and ASCII phone search guard; stable order, blank ignored, 15 default/100 clamp, primary read-only repeatable-read count/page/eager load snapshot, safe out-of-range and no offset overflow. No N+1; child/Guardian list columns only; target 3 nonempty/1 empty domain SELECTs. |
| [ ] T26 | T25 | ChildDetailQuery + ChildListResource/ChildResource exact projections, short primary read-only snapshot for detail, 2 domain SELECTs target. Compute completed calendar years using single Africa/Cairo date (March 1 anniversary in non-leap year for Feb 29); null age, ISO date-only birthDate, enum int, hasPhoto bool; no photo_path, notes/address/birthDate in list, no lazy loading. Test leap day and Egypt midnight boundary. |
| [ ] T27 | T18,T26,T14 | ReadChildPhoto: authorized projected primary PK/id/key, validated bounded private bytes, one authoritative reread when replacement/removal races read; missing Child/null 404, unchanged corrupted/missing ref safe 500. No caller path/public link; actual Content-Type, inline fixed filename, length, private no-store, nosniff; verify native GET/HEAD and denied access before file read. |
| [ ] T28 | T20,T21,T22,T23,T24,T26,T27 | Wire ChildController/GuardianController and existing People route include exactly 10 definitions/9 capabilities, no extra route. ApiResponse GET empty message, POST 201 [], other mutation 200 [], Arabic translation keys, exact errors/envelope/X-Request-ID, private/no-store sensitive JSON; no photo write endpoint/guardian CRUD bypass. Assert route list/cache behavior, no unsupported methods/extra body/query/files. |
| [ ] T29 | T08,T06,T14 | Implement/register five Select providers in PeopleServiceProvider beside customers: guardians active incl unlinked, childFilterGuardians EXISTS any child regardless of either status; id/label only, stable name/id, primary read one per data provider. Three static enum providers incl children.show OR; 0 domain SELECTs. SensitiveQueryScope on data reads; Core unchanged, exact 11 live keys, max 5/batch, full options, no cap/count/server search/pagination, children key deferred. |
| [ ] T30 | T28,T29 | Finish ProtectSensitiveQueries and SensitiveQueryScope integration for children/guardians paths and provider reads; safe nested dontFlash, explicit input handling, family_outcome report allowlist, localized field errors, no PII/SQL bindings or file paths. Preserve query-log/dispatcher restore and prior scopes even on fault; no routine 4xx/success log, cleanup warning without private values. Verify no private access via serialization, logs, public disk, unsupported query or denied request. |

### Phase G — Native HTTP, concurrency, failure and regression (T31–T37)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [ ] T31 | T12,T28,T29,T30 | Extend existing guarded AuthenticationRaceHarness/native HTTP fixtures and metadata-only instrumentation, real DB independent connections and cookies/CSRF, guarded temporary file root, no production test hook exposure. Assert exact test guard before any reset. Test route/admission/auth status, request IDs, zero domain reads/writes when denied, instrumentation does not weaken sensitive suppression. |
| [ ] T32 | T31 | ChildReadHttp/ChildWriteHttp/GuardianWriteHttp tests: valid existing/new registration, all invalid shape/type/limits/date/phone cases, duplicate incl inactive, same name other Guardian, independent Customer number, ordinary full edit, shared guardian edit, reassignment all variants, same state/status, unused delete retains Guardian. Exact DB/HTTP contracts, literal filter/sort/pagination/age/snapshot and no extra fields. Trace AC01–AC18; real downstream history not yet implemented. |
| [ ] T33 | T31 | FamilyAuthorizationHttp/FamilySelectHttp: all nine independent permissions, defaults/custom roles including show-only enum reads, revoked/disabled/expired native session and CSRF, no implicit guardian read or role bypass; five providers complete and deterministic, no extra fields, all requested keys authorized before reads in both orders; valid 5 distinct, 6 rejected, previous six unchanged, no N+1/cap. |
| [ ] T34 | T31,T17,T19 | ChildPhotoHttp/ChildPhotoInfrastructure tests: native multipart create/update, strict method override, JSON retain/remove, file conflicts/errors, corrupted/oversize/animated/spoofed/trailing images, metadata/size/dimensions, private GET/header behavior, key uniqueness/symlink/path protection, denied no reads, reference-safe known/unknown cleanup and synthetic file recovery; full Avatar regression incl Identity photo update. |
| [ ] T35 | T32,T33,T34 | FamilyRaceHttp: real native concurrent duplicate registration/phone/rename/reassociation, create/transfer vs deactivation, two full updates, status vs transfer, edit/delete, shared guardian, permission revocation/session invalidation while waiting, photo replace/remove/read/delete and count/page consistency. Both orderings where meaningful, assert winner/loser and actual final database/file state, no orphan or unauthorized domain read/write. Verify locks/order and no stale overwrite of independent fields. |
| [ ] T36 | T35 | FamilyFaultHttp/FamilyConstraintErrors: real 1205/1213 (not mock only), failures after Guardian insert/Child DML, exact named duplicate vs unrelated CHECK/FK/key, confirmed rollback, lost commit ack after actual commit exactly once, postcommit session/response fault, timeout restore/disconnect, staged storage failure/ref check/cleanup fault. Verify actual data/files, safe 500/503, no replay/false success/unreferenced deletion. Future protected FK tests delegated to actual owning features, no fake tables. |
| [ ] T37 | T33,T34,T36 | FamilyPrivacyTest + cross-module scope regression: no names/phones/notes/addresses/DOB/path/files/raw SQL/bindings/tokens in logs/errors/flash; no domain queries when denied; restore query dispatcher/logging; binary read privacy. Verify exact resources and scope (no unrelated module, package, guardian delete, photo mutation or children selector). All prior Customer/Activities/Identity/Core contracts retained. |

### Phase H — Performance, CI, final review and merge (T38–T41)

| Task | Dependency | Work and required evidence |
|---|---|---|
| [ ] T38 | T32,T33,T34,T35,T36,T37 | FamilyPerformanceTest guarded synthetic 200/500/2,000/10,000 children with varied active/inactive/unlinked Guardians, sibling distribution, names/optional data/photos; >=3 samples per relevant read/write, median/max, full option cardinality, query counts, returned/examined rows where measurable, EXPLAIN, bytes/memory, lock wait/transaction/commit/throughput and image CPU/elapsed/output. Verify 3/1/2/1 targets and one per data select, zero enum, no N+1. Report growth and justify any index change via review, no fabricated SLA/cache. |
| [ ] T39 | T07,T12,T37,T38 | Complete fourth family-preflight job in ci.yml, retain existing foundation/activity/customer jobs and earlier preflight/test coverage. Nonzero test discovery for required groups, real schema/forward, grants, native HTTP, photo/race/fault/privacy/performance. Composer locked validate/platform/audit, full PHPUnit, Pint, scope/module and route cache. Expected 13 migrations/37 route entries/27 definitions/11 providers verify actual counts. Inspect exact-head four job logs, actual results/ACs; repair scoped issues, rerun full checks. |
| [ ] T40 | T39 | Finalize implementation PR summary and task/AC evidence with exact commit/tree/run/job IDs, actual migration/provision safety, measured plans, known risks and deferred owning-module obligations. Verify all applicable tests passed, exact diff and unchanged dependencies. If evidence-only commit changes head, require exact new green CI before readiness. No production operations. Ready for Review only with all required runtime evidence. |
| [ ] T41 | T40 | Obtain explicit feature merge approval, recheck exact reviewed head/base and required CI, merge only feature PR to develop; verify merged commit/tree/HEAD. Update single handoff and task/AC checkpoint with actual evidence (avoid repeated status-only commits), next Employees Core review per approved delivery order. Production release/backup verification/migrations/grants remain separate protected approvals. |

## 3. Acceptance criteria traceability

AC08 is Passed on actual guarded MySQL schema evidence. The remaining 27 criteria are Not Run for full feature acceptance; partial database evidence is not proof of HTTP/business behavior. The definitions remain authoritative in spec section 8. Evidence must be recorded against exact implementation SHA and real CI runs/jobs.

| Criterion | Related tasks | Result |
|---|---|---|
| AC01 | T20,T32 | Not Run |
| AC02 | T16,T20,T32 | Not Run |
| AC03 | T19,T20,T32,T36 | Not Run |
| AC04 | T13,T14,T32,T34 | Not Run |
| AC05 | T04,T06,T24,T32,T35 | Not Run |
| AC06 | T04,T06,T20,T21,T32,T35 | Not Run |
| AC07 | T06,T07,T32 | Not Run |
| AC08 | T04–T07 | Passed — CI 46256801573, Family job 141327134218 |
| AC09 | T21,T32,T34 | Not Run |
| AC10 | T24,T26,T32 | Not Run |
| AC11 | T23,T32,T35 | Not Run |
| AC12 | T16,T23,T32,T35 | Not Run |
| AC13 | T22,T24,T32 | Not Run |
| AC14 | T16,T23,T24,T32,T35 | Not Run |
| AC15 | T19,T22,T32,T34 | Not Run |
| AC16 | T05,T22,T32,T36 (F02 actual scope only; downstream owner evidence deferred) | Not Run |
| AC17 | T25,T26,T32,T35,T38 | Not Run |
| AC18 | T26–T28,T32,T37 | Not Run |
| AC19 | T29,T33,T38 | Not Run |
| AC20 | T29,T33,T37 | Not Run |
| AC21 | T08–T12,T14,T15,T33,T35 | Not Run |
| AC22 | T14,T15,T31,T33,T35,T37 | Not Run |
| AC23 | T13,T14,T17–T21,T28,T34 | Not Run |
| AC24 | T27,T30,T34,T37 | Not Run |
| AC25 | T35 | Not Run |
| AC26 | T15,T36 | Not Run |
| AC27 | T18,T19,T34–T36 | Not Run |
| AC28 | T38–T40 | Not Run |

AC16: verify F02's actual FK design, unused Child delete and Guardian retention, and record downstream obligation; no claim of running non-existent subscription, attendance or financial dependency tests. Future eligibility/financial behavior in AC14/AC16 is not F02 runtime scope. AC28 requires actual measurement and all required checks, not a hard-coded latency SLA.

## 4. Verification and execution checkpoint

| Gate | Status / evidence |
|---|---|
| Written spec and technical plan | Reviewed in conversation; documentation files on PR #20 |
| Task list review | Passed: 41 ordered tasks, no invalid dependencies, exact 28 AC mappings, 77 valid relative links; PR #20 exact reviewed head a7f8ee0d7001a46897d5260a02501f4b8bea37d8 CI 46254891517 all 3 jobs successful (293/23,119, 257 Pint files, 27 routes) |
| Documentation-only PR merge | Passed: PR #20 merged at 2026-11-29T11:12:35Z; develop 4ab04873d2df08970e863b3b06cee132517646f2; identical reviewed tree 42484adeb41c0ed862b551c48c8a012072cb2549 |
| Implementation authorization and branch | Passed: user explicitly approved; branch created from exact verified develop |
| F02 schema/collation and forward migration | Passed — actual MySQL8.0.46 FamilySchema 4/232, FamilyForwardMigration 1/98; 42 preflight checks, 14 collation pairs, 8 literal search cases |
| Permission provisioning and regression | Not Run |
| F02 HTTP / native multipart / private file | Not Run |
| Concurrent and fault tests | Not Run |
| Synthetic performance (200/500/2k/10k) | Not Run |
| Full PHPUnit/Pint/Composer/scope/route cache | Not Run for F02 |
| Exact implementation-head CI (four jobs expected) | Not Run |
| ACs | 1/28 Passed (AC08); remaining 27 Not Run |
| Tasks | 24/41 completed |
| Feature merge | Pending separate explicit approval |
| Production operations | Not authorized / not run |

At each milestone record: task IDs, exact commit/tree, command and environment, actual job/test result and safe counts, any unresolved issue, next dependency. Do not create a second handoff. For final merge verify reviewed tree and actual develop; use PR evidence and handoff to avoid an infinite documentation-only CI cycle.

## 5. Initial implementation checkpoint (T01–T04)

- T01: verified final docs-only head a7f8ee0d7001a46897d5260a02501f4b8bea37d8, 10 Markdown files/3 ahead/0 behind, 41 tasks and 28 AC mappings, 77 valid links, exact baseline CI [46254891517](https://github.com/m-hassan00096/kids-area-api/actions/runs/46254891517): all 3 jobs successful, Foundation 293 tests / 23,119 assertions, 257 Pint files, 27 routes. T02: user approved docs merge ("تمام كمل"), GitHub confirms merge 4ab04873d2df08970e863b3b06cee132517646f2 and exact reviewed tree 42484adeb41c0ed862b551c48c8a012072cb2549; separate implementation approval "تمام موافق", branch created from exact develop. No runtime changes on develop.
- T03: verified source inventory eleven migrations, three active module definitions (Identity, Activities, People), locked Laravel 12.73.0, Sanctum 4.5.0, nwidart 12.0.6, Spatie Permission 6.25.0, Query Builder 6.4.4, Pint 1.30.4, PHPUnit 11.5.58. Existing baseline runtime 27 routes/18 permissions/6 providers from verified prior CI; fourth job rechecks runtime environment, module/routes and exact empty baseline. T03 unchecked until real guard/inventory evidence.
- T04: added tests/Support/family-catalogue-preflight.php with exact candidate plan DDL, isolated empty-service guard, eleven historical migrations, actual schema/constraint checks, direct rejected writes, collation equality vs unique index, literal grouped LIKE, rollback and baseline preservation. New family-preflight CI job only; existing jobs unchanged. Arabic/Unicode pair outcomes are observations for review, not fabricated expected values; explicit invariants tested. No registered Family migrations or data/grant changes yet. T04 unchecked pending actual CI logs and collation review.

## 6. T03–T07 checkpoint

- T03/T04 Passed: Exact preflight head bc51bc9016610fda9d2af841f4eb83d9f5265d39, [CI 46256368421](https://github.com/m-hassan00096/kids-area-api/actions/runs/46256368421), Family job 141325779521 completed success. Real PHP8.2.36/MySQL8.0.46/InnoDB strict UTC, GD/fileinfo, 11 historical migrations, 27 routes, locked versions; 42 constraint/integrity checks (33 native rejected cases), 14 equality/unique/LIKE observations, 8 literal search cases; zero fixture rows after rollback and baseline preserved. Actual collation: English case/accent, trailing space, Arabic diacritics and Unicode canonical accent equivalence produce duplicate conflict; hamza/alef, madda/alef, ya/alef maqsura, ta marbuta/ha, tatweel and distinct Arabic names are distinct. LIKE differs from equality for diacritics/trailing spaces/canonical decomposition. Retain reviewed utf8mb4_unicode_ci; no extra normalization; actual migrated tests pin all observed outcomes.
- T05–T07 authored: exactly two forward migrations (000012/000013) using the measured DDL and guarded down; four integer enums with Arabic translations, safe fillable Child/Guardian relationships/defaults/casts; actual metadata/direct constraint/collation tests and populated 11-to-13 forward migration with synthetic Avatar bytes, prior role/custom grants, markers and customers preserved. Forward test uses independent parent CREATE then resume; repeated migration no-op. Existing full-schema CustomerSchemaTest total and IdentityScopeTest table inventory updated only to reflect these two new tables; historical CustomerForwardMigrationTest unchanged. New Family focused CI step. All T05–T07 unchecked pending actual exact-head job/log evidence. No downstream tasks authorized in this checkpoint.

- **T05–T07 Passed:** Verified exact runtime/test head 361e0196aad4c9656b54409da5bde3b7f78d3f46, [CI 46256801573](https://github.com/m-hassan00096/kids-area-api/actions/runs/46256801573), Family job 141327134218 completed success, all 14 steps. MySQL8.0.46 candidate preflight repeated, actual FamilySchemaTest 4 tests/232 assertions, FamilyForwardMigrationTest 1/98, CustomerSchema + IdentityScope 4/204, Pint 268 files. Populated 12 historical tables preserved: 11 migration records, 18 definitions, 23 role permission grants, 4 roles, 4 users, 4 role bindings, 3 customers, 2 activities, session, throttle, two old markers; synthetic avatar reference/bytes unchanged, private fixture backup serialization round trip, independent parent CREATE then forward resume, exactly two empty new tables and two additional ledger records (13 total), repeated migration no-op. No grants in migrations. Test-only exact port/socket guard strengthened before reset; no runtime change from first passing schema head e131c0023f6d6d41e157b812455230a0b9402663.
- Full existing regression/whole CI remains a later gate; only the focused Family job and its actual steps are asserted here. Do not treat an evidence-only commit as a new runtime test run. All applicable exact-head CI required before feature merge.

User subsequently authorized T08–T12 continuation. T07 exact evidence-head c0290bf7bbe9e08136203e37b6d857f751859dde [CI 46256956681](https://github.com/m-hassan00096/kids-area-api/actions/runs/46256956681): all four jobs completed successfully. No production access, dependency changes or automatic merges.

## 7. T08–T12 implementation checkpoint
- Implemented FamilyPermissions nine exact definitions and five Reception defaults; aggregate catalogue 27, six essentials unchanged. Identity-owned FamilyCatalogueGrants uses prior two markers, manager mutex, additive native grants and last marker. Explicit guarded CLI and bootstrap prerequisite wired; routine seed definitions only on existing installation. No new migrations/routes/select providers. Existing schema and historical fixtures untouched.
- Authored focused FamilyProvisioningTest and guarded independent MySQL overlap/shared-cache commit and rollback tests; adapted live catalogue, bootstrap, auth, role and select assertions, retained historical fixture baselines. Dedicated Family job discovery and regression steps. Exact-head runtime checks/Pint not yet verified; T08–T12 remain unchecked, AC21 Not Run. No T13+ or live provisioning, merge, deployment.

- Follow-up source audit: exact prior inventory identified a remaining live Customer Select option-count assertion; updated 18 to 27 only for that live response. Added a guarded postcommit cache-failure test (committed grants/marker remain committed; sanitized warning; repeat does not regrant). Historical 18-definition fixtures remain unchanged.

- CI 46258385793: corrected Customer Select regression passed; Family focused 21 passed / 1 failed because the additional test used unavailable Mockery via Log::spy, not a runtime provisioning failure. Replace with existing Laravel MessageLogged listener and retain the strict warning/commit/marker assertions. No package addition; rerun exact head.

- **T08–T12 Passed:** Exact runtime/test head `28133e188396d541e59a8f7aa2e3b5e9f8dc919d`, [CI 46258516545](https://github.com/m-hassan00096/kids-area-api/actions/runs/46258516545), Family job 141332593091 success: Family schema 4/232, forward 1/98, Customer schema + scope 4/204, Family provisioning/concurrency 22 tests/579 assertions (including actual lost commit acknowledgement, native marker rollback, failed grant, independent overlap, shared cache commit/rollback and postcommit cache warning), Identity/Activity/Customer grant regression 66/1589, Pint 273 files. Customer job 141332593289 and Activity job 141332593341 success; Customer Select/authorization 4/314, provision 14/336, race/fault 8/502, performance 5/875. Foundation full CI still running at observation; no all-job success claimed. Runtime code unchanged since a7011c93; follow-ups only tests/docs. No real provisioning or production operations. T08–T12 checked. AC21 remains Not Run for full acceptance because later transport/authorization/HTTP tests are required. Next T13–T16 only on continuation. PR #21 remains Draft; no merge or dependency/schema changes in this phase.

## 8. T13–T16 implementation checkpoint
- Authored shared exact canonical ChildInput/GuardianInput, six write FormRequests, Family capability admission and normalized JSON/native multipart transport, scoped FirstPartyCors and trim/empty exclusions; metadata checks only (full image decoding deferred T17). No production Family route registration. FamilyMutation owns one primary outer transaction/one attempt with live Identity staff checks, five-second lock wait and safe known/uncertain outcome; exact named native duplicate mapping; ResolveGuardian uses ascending PK locks and explicit new insert only, with caller-owned transaction. No new schema/dependencies. Added guarded synthetic native HTTP/DB boundary fixtures and CI discovery, canonical validation tests, actual constraint mapping, real lock timeout, native SIGNAL 1213 mapping only (actual competing deadlock deferred T35), actual lost commit ack, fresh authority, duplicate/inactive/missing and rollback, ordered Guardian locks. T13–T16 remain unchecked until focused exact-head evidence; full production API/CRUD, photo content processing and ACs pending. No T17+ implementation or live operations.

- Previous evidence-head CI 46258726348 Foundation reached the Users/Avatar/Select suite: 77 passed, 1 failed (SelectRegistryProviderTest expected 17 instead of 26 after excluding one deliberately wrong-case key from current catalogue 27). Corrected this live test count only, retaining exact invalid-key/alias checks; include provider test in focused Family regression. Historical fixtures unchanged.

- **T13–T16 Passed:** Exact head 8520e8835d116c9b43b63f9679ed0dc0457960fe [CI 46259239719](https://github.com/m-hassan00096/kids-area-api/actions/runs/46259239719), Family job 141334862938 succeeded: 61 boundary tests/395 assertions, 69 grant/provider regression/1663, 22 provisioning/concurrency/579, schema 4/232, forward 1/98, Customer/scope 4/204, Pint 293 files. Customer and Activity jobs also succeeded; Foundation still running at initial observation. T13–T16 checked; AC08 only remains Passed for complete acceptance; other ACs still require later evidence.

## 9. T17–T24 implementation checkpoint
- Shared ImageFormat/ImageNormalizer/NormalizedImage extracted with Avatar-compatible adapters; independent private ChildPhotoStorage/lifecycle, immutable exclusive file keys, root overlap/ancestor guards, bounded verified I/O, reference checks and known/unknown outcome cleanup. Seven explicit Family Actions use canonical inputs, fresh staff transaction, PK locks and reviewed state transitions. Guarded native HTTP fixture invokes actual Actions without registering production routes. Added photo/Actions/Avatar regression CI. No package, migration, production route or historical data change. Synthetic backup round trip only; hosting backup/recovery remains release gate. T17–T24 unchecked pending test evidence. No T25+ or merge.

- Follow-up test audit: rename helper to avoid Laravel inherited call() collision; guarded namespaced native write/close fault injection checks partial own-candidate cleanup and no DB writes; duplicate photo staging and reassociation conflicts verified by authored tests; synthetic backup restores original reference/bytes into an isolated private root. No runtime change in this follow-up.

- **T17–T24 Passed:** Exact tested head `b9e3e7eec8ec003de029b05fbbddce4f9ff6b816`, [CI 46259881437](https://github.com/m-hassan00096/kids-area-api/actions/runs/46259881437), Family job 141336902417 all steps successful: Child photo infrastructure and actual seven Actions 7 tests/319 assertions (native exclusive storage, partial write/close cleanup, exact-reference synthetic restore, known rollback and lost commit acknowledgment, duplicate staged cleanup, external source change); Avatar compatibility 11/650; Family boundary 61/395; Identity/grant/provider regression 69/1663; provisioning/concurrency 22/579; Family schema 4/232, forward 1/98, Customer/scope 4/204; Pint 309 files. Customer 141336902414 and Activity 141336902186 jobs passed. Foundation full suite still running at observation; no all-job success claim. Runtime code unchanged since 89953fd2; follow-ups corrected inherited test helper name and expanded test-only coverage. No dependency/migration/production route changes or live operations. T17–T24 checked; stop at T24. Next T25–T30 only on user continuation. Actual hosting backup/restore and downstream owner deletion guards remain separate gates; no production endpoints yet.


- **T25–T30 implementation checkpoint:** Actual People routes, typed queries/resources and snapshot, authorized read-photo, five registered selects, privacy controls and guarded HTTP tests implemented. T25–T30 remain unchecked pending actual exact-head evidence; T31+ and merge deferred.
