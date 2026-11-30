# Feature Specification — Employees Core (F01)

> Status: **40/40 tasks verified; 20/20 applicable backend ACs Passed; F01 merged.** F01 merged in [PR #23](https://github.com/m-hassan00096/kids-area-api/pull/23) into develop `41876814d26cf59f1e26698db98ed8fc0c96afc7`; reviewed head `cc1a854f4be848bb2160e991062e616869b327bb`, tested merge tree `1d8104b1a02323230d89e5175476e512357ea5d3` identical. Final [CI 46419777790](https://github.com/m-hassan00096/kids-area-api/actions/runs/46419777790) 5/5 green; Foundation 482 tests / 58,243 assertions, Pint 419 files, Composer checks passed. T01–T40 verified, 20/20 backend ACs Passed. Earlier run 46416355071 (482/58,443) remains historical, not relabeled. No separate post-merge CI or production operation claimed.
> Baseline: develop `a355c8dc1ca2ec82b3deb6a3d5d74abd0751ffc2`, People F02 merged PR #21; verified four-job CI 46267040288, 415 tests / 42,588 assertions, 13 migrations, 37 routes, 27 permission definitions, 11 Select providers.
> Module authority: [Employees](../../../docs/03-modules/employees.md), [Identity](../../../docs/03-modules/identity.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [API](../../../docs/02-standards/api-standards.md), [Database](../../../docs/02-standards/database-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md).

## 1. Goal, actors and boundaries

Internal, single-location staff application. Authorized Manager or custom-role staff administer jobs and employees. Employees need not have login or contract. One job and at most one login per Employee; job is not Role. Two frontend tabs: General Information (employee CRUD, including photo/status) and Login Account (optional account after employee saved). Independent saves; no standalone ordinary Users Management, no existing-User picker. No child/guardian login. Identity owns canonical User, roles, passwords and sessions. Employees owns personal profile/job/attendance type, later employment contracts.

Included: two tables, five Jobs CRUD routes, five Employees CRUD routes, two account mutations, ten independent new capabilities, four Select providers and narrow Identity integration. No contract/payroll/attendance/shifts/groups/trainer assignment or generic file/audit platform, no separate status/photo/account-read routes, no new package, queue, Redis, scheduler, soft delete, extra history table, stored hire date, gender/birth date/employee code/NID. F02 contracts separately reviewed; hire date then derived from earliest contract start or null.

## 2. Functional scenarios and rules

| Scenario | Required outcome |
|---|---|
| Create job | Required unique name, active default; return 201 |
| Edit job | Full name and isActive; reactivation permitted; cannot deactivate if referenced by any employee, including inactive |
| Delete job | Only zero references; restrictive FK, no automatic reassignment |
| Register employee | Required active job, name, attendance type; optional phone/address/notes/photo; active default; account null; return new ID |
| Update employee | Full ordinary data and status; retain photo on omission; choose eligible active job, allow inactive employee data corrections; names may repeat |
| Create login | Saved active employee with no account; valid credentials and active Role; atomically create and link exactly one active canonical User |
| Edit login | Existing account only; independent credential/role/status edit, optional password; account may be stopped while employee active |
| Stop employee | Disable linked active account and revoke sessions atomically; require both permissions when linked active account is affected |
| Reactivate employee | Employee active; account remains unchanged/disabled until separately authorized activation |
| Activate login | Only for active employee, eligible Role; never restore revoked sessions |
| Delete employee | No linked account or actual protected references; otherwise 409, recommend deactivation; preserve jobs and other history |
| Delete/unlink account | Not supported; disable instead. No automatic linking existing accounts or auto-created account from general save |

No historical attendance reinterpretation upon job/attendance type edit; exact F01 behavior permits ordinary changes before Workforce exists. Future downstream features must add real reference constraints and define changes preserving history, not placeholder tables.

## 3. Data model and validation

Only jobs and employees domain tables. Exact DDL/collations/constraint names/migration names and verification in plan.

| Table | Field | Rule |
|---|---|---|
| jobs | id | unsigned BIGINT primary key |
| jobs | name | UTF-8 string, nonblank after trim, 1–255, unique including inactive |
| jobs | is_active | integer-backed status 0/1, default 1 |
| employees | id | unsigned BIGINT primary key |
| employees | job_id | required restrictive FK, active assignment |
| employees | user_id | nullable unique restrictive FK users.id, server assigned; never ID 1 |
| employees | name | UTF-8 string, nonblank after trim, 1–255, not unique |
| employees | phone | nullable unique string of exactly 11 ASCII digits, leading zeros preserved; no prefix or international normalization |
| employees | address | nullable string max 500 |
| employees | notes | nullable string max 2000 |
| employees | photo_path | nullable generated public-photo key, no client path; unique reference |
| employees | attendance_type | integer-backed enum SHIFT=1, CLASS=2 |
| employees | is_active | integer-backed status 0/1, default 1 |
| both | created_at, updated_at | internal timestamps |

Use int-backed enums for fixed statuses/attendance type and localized Arabic labels; DB unsigned TINYINT/checks as reviewed in plan. Both optional contacts/ordinary text fields clear to NULL on omitted/null/empty update, normalize outer whitespace of personal display text; phone must be 11 ASCII digits after outer trim or NULL. No cross-table phone uniqueness or automatic merge. Reject duplicate valid phone/job name via validation and real DB unique constraint race mapping 422. Validate assigned job at mutation time. Existing job reference cannot be made inactive under normal commands.

Full PUT semantics: required ordinary fields present; no arbitrary ID, timestamps, userId, nested account, role or password input in employee general data. Create cannot override status; update isActive required 0/1. Exact integer/positive-ID JSON types (native numeric strings for multipart explicitly normalized); reject unknown keys, arrays for scalar fields, unsupported sort/filter/include, malformed/ambiguous transport. Apply the established native HTTP/multipart method-override scope only to employee general update when necessary; no unrestricted method spoofing or new parser. Limit photo validation and sensitive request redaction; precise native parser constraints in plan.

## 4. Routes, permissions and API responses

All under /api/v1; standard first-party stateful Sanctum, current eligible staff session, native CSRF for writes, current effective permissions, authorization before target lookup, current authority/target state rechecked inside transaction. Existing ApiResponse and ApiErrors with integer HTTP status codes, Arabic translated messages, camelCase public fields/snake_case DB. GET success message empty; all mutations 201 create or 200 update/delete, data [] except employee create minimal {id}. Explicit Resources; no raw Eloquent serialization.

| Method | Endpoint | Required capability |
|---|---|---|
| GET | /jobs | employees.jobs.index |
| GET | /jobs/{id} | employees.jobs.show |
| POST | /jobs | employees.jobs.store |
| PUT | /jobs/{id} | employees.jobs.update |
| DELETE | /jobs/{id} | employees.jobs.delete |
| GET | /employees | employees.employees.index |
| GET | /employees/{id} | employees.employees.show |
| POST | /employees | employees.employees.store |
| PUT | /employees/{id} | employees.employees.update; plus identity.users.update for deactivation of active linked User |
| DELETE | /employees/{id} | employees.employees.delete |
| POST | /employees/{id}/account | employees.employees.show AND identity.users.create |
| PUT | /employees/{id}/account | employees.employees.show AND identity.users.update |

Exactly ten new technical capabilities in table; initial Manager-only grants via one reviewed additive provisioning marker/command, no reception by default, custom roles supported, no role-name bypass, ordinary seeding never restores revoked grants. Account projection on GET employee detail separately requires identity.users.view. Permission absence omits account key (not null and no account existence indicator); with permission, null means no account. Account mutations may be independently authorized even when actor cannot read credential detail, matching existing separate Identity write/view policy; UI hides account detail without view. No separate change_status or photo permission. Public image read exception described below. Keep existing role/provider permissions. Expected 27+10=37 permission definitions; 11+4=15 providers; 13+2=15 migrations; routes 37+12-3=46 target if exactly three retired, verify actual rather than assert current state.

### 4.1 Jobs requests and responses

POST /jobs JSON {name}; PUT /jobs/{id} JSON {name,isActive}. No separate status request. Detail/list item exactly {id,name,isActive}; no timestamps or employee counts. Jobs list standard data.items/data.pagination, search by name, exact status, deterministic default newest first, allowed id/-id/name/-name (name ties id ASC); positive page, default 15, cap 100. Job active or inactive visible to authorized index/detail; linked deactivation/delete -> 409. Create/update/delete data [].

### 4.2 Employee general data

POST /employees JSON without file; multipart with photo. Fields name, jobId, attendanceType, phone?, address?, notes?, photo?. Success 201 example:

```json
{"success":true,"message":"تم إضافة الموظف بنجاح.","data":{"id":12}}
```

PUT /employees/{id}: full name, jobId, attendanceType, isActive; optional phone/address/notes clear if omitted/null/empty. Photo exceptions in §6. No account fields accepted. All other writes return data [] with localized success message. If name changed, synchronize required users.name for linked non-founder through narrow Identity-owned projection operation under same transaction; employee update is sufficient for that name-only change, no authority to change username/email/role/password/account flag independently. If combined with deactivation, additionally require identity.users.update when target login is active. Failure rolls back employee, projection, account state, sessions and file reference as one authoritative unit.

GET /employees list item exactly:

```json
{
  "id": 12,
  "name": "أحمد محمد",
  "phone": "01000001234",
  "job": {"id": 3, "name": "استقبال"},
  "attendanceType": 1,
  "photo": "https://example.com/storage/employees/opaque-generated-name.webp",
  "isActive": 1
}
```

Photo string URL or null. No hasPhoto, account, address, notes, salary, hire date, timestamps, raw path or related histories in list. Detail same fields plus address, notes, and authorized account projection:

```json
{"account":{"userId":5,"username":"ahmed","email":null,"role":{"id":2,"name":"reception"},"isActive":true}}
```

This illustrates only the additional account field; actual detail includes all listed general fields. Preserve role null for missing/ambiguous/anomalous role, no arbitrary role pick. Existing boolean User account flag independent of integer Employee/Job flags. No passwords/hash/auth_version/grants/session data in Resource. Use approved founder private avatar behavior separately, not part of employee account projection.

### 4.3 Employee list query

GET /employees?filter[search]=...&filter[jobId]=3&filter[attendanceType]=1&filter[isActive]=1&sort=-id&page=1&perPage=15. Use installed Spatie Query Builder. Trim bounded search (proposed implementation default max 100 characters, matching People F02; blank means no search); grouped literal name OR phone match AND exact independently supplied filters, bind and escape LIKE wildcards. Default includes both statuses; active-only jobs dropdown is assignment/filter choice, server exact job ID may filter retained jobs. Sort id/-id/name/-name, default id DESC, name tie id ASC. No unapproved fields/includes/sorts. Same pagination for Jobs; integer page/perPage positive, clamp valid >100 before query; data.items and data.pagination {total,currentPage,perPage,lastPage}; empty [] with metadata. No N+1; count/rows/eager job projections consistent, no account queries per list row. Exact query shape/index/explain in plan.

## 5. Login Account and Identity cutover

POST /employees/{id}/account JSON:
```json
{"username":"ahmed","email":null,"roleId":2,"password":"example1234","passwordConfirmation":"example1234"}
```
PUT /employees/{id}/account JSON:
```json
{"username":"ahmed","email":null,"roleId":2,"isActive":true,"password":"","passwordConfirmation":""}
```
Full ordinary update username, email (present nullable), roleId, boolean isActive. Username case-sensitive exact ASCII allowed characters A–Z/a–z/0–9/dot/underscore/hyphen 3–50; no hidden case/trim. Optional email valid RFC <=254, preserve case, case-insensitive unique across retained accounts; null/empty allowed, invalid whitespace rejected per existing Identity. Create password >=8 exact confirmation, Argon2id; absent/null/empty update preserves hash, nonempty requires exact confirmation, no self reset (Profile current password instead). Nonempty confirmation without password invalid. Creation active default, active Role required, no new direct grants. Existing inactive assigned Role can be retained for ordinary edits but cannot be newly assigned or used to enable disabled account. Preserve actual Identity role anomaly/one-role protection, no automatic repair. Username/email duplicate 422 even under race. Account data and password-bearing SQL/request/log redaction exactly existing Identity rules. No name, phone, photo/avatar, raw userId, status override on create or arbitrary account selection. Existing required users.name copied/synced, phone/avatar null on new linked accounts; existing columns retained. POST account 201, PUT 200, data [].

User ID 1 remains protected standalone: cannot link to employee, disable/delete, reset by another actor or change own password outside Profile. Bootstrap before employees exist (after required reviewed catalogue provisioning). Old routes:
- retire GET /users, POST /users, DELETE /users/{user};
- retain GET /users/{user}, PUT /users/{user}, GET /users/{user}/avatar only for founder actor and founder target, same original input/output/permissions/private avatar safeguards, deny other targets without leaking records;
- unchanged Auth, Me, logout, Profile password, Roles/Permissions, existing Select Registry providers. Existing `userFilterRoles` remains compatibility key (not needed for new UI); retain `identity.users.delete` definition, no deletion route. No standalone User creation/deletion in target. Old contract tests are baseline evidence, not target behavior; update target tests explicitly, preserve unrelated security/role/session/privacy coverage.

**Upgrade/release gate:** existing non-founder unlinked accounts, if any, must be inventoried and separately resolved before cutover; do not create/link/delete/disable them automatically, guess by name/phone, or perform live data operations. Fresh installations require only founder standalone; all newly created ordinary accounts linked. Ensure actual rollout is coordinated with frontend and nine-capability provisioning. Exact preflight failure behavior, atomic activation/marker and manual resolution are plan/release items.

Last viable administrative path: preserve six existing essentials (identity.users.view/create/update, identity.roles.index/show/update), add employees.employees.index/show/store: nine after cutover. A viable active User with one active web Role, no direct grants/anomalies and all nine qualifies regardless of Role name. Linked account eligibility cannot conflict with inactive Employee. A protected founding account without the grants does not automatically count. Do not introduce role bypass or new lock/sentinel. Existing manager-row mutex shared with all relevant Employee/Identity/Role/grant operations; check effective state at commit boundary. Provision new definitions/Manager grants through reviewed additive process, ensure viable nine-set before switching target; no automatic repair/regrant of unrelated permissions. Failure must preserve viable previous state. Fresh bootstrap validates required catalogue/markers. Exact testable upgrade ordering belongs to plan.

## 6. Employee photo (approved public URL exception)

Upload/replace/remove only within employee general create/update. Optional one scalar multipart file photo; static JPEG/JPG/PNG/WebP, <=2 MiB, input width/height <=2048, shared bounded format-aware validation and GD re-encode <=512x512 preserving aspect ratio, strip metadata, no upscale. Verify actual content, extension, dimensions; reject corrupt/unsupported/animated or visible invalid repeated arrays/extra file fields; native PHP retained-file limitation per existing image implementation. No custom parser, base64 or DB BLOB.

Omitted/null photo on edit retains current; new file replaces; removePhoto:true removes. Supplying new file and removePhoto true is invalid. Only update permits removePhoto. Failed write leaves previous DB/file consistent; new unique opaque image key, never original filename/name/phone/sequential employee ID. Stage new bytes before DB reference, delete old bytes only after known successful commit and ownership/reference verification; known rollback cleans candidate; ambiguous outcome retain possible references, no blind retry. No separate photo API, query mode or upload endpoint.

Approved narrow public storage exception: `photo` URL in employee list/detail directly loadable by browser, or null. Anyone possessing URL may view; keep all other Identity avatars, People child photos and sensitive documents private, no public private-root link. Dedicated public employee photo namespace; non-executable canonical static images, no directory listing, no client path, no raw server path. Employee JSON and all upload/change/delete actions still require current permission. Cached/downloaded copies not revocable. Include public photo directory with daily DB/private file backups, isolated restore/serving verification before release. Exact disk/URL/web server and fault handling in plan.

## 7. Selects

Use existing GET /api/v1/selects?selects=jobs,attendanceTypes,employeeStatuses,jobStatuses,roles. Return complete authorized options, requested key order, data array {label,options:[{value,label}]}; max 5 distinct keys, validate all then authorize all before provider reads; unknown/malformed/duplicate 422, any unauthorized 403 no partial outputs. Four new providers, reuse roles.

| Key | Options | Any of these permissions |
|---|---|---|
| jobs | active job id/name, name ASC then id ASC | employees.employees.index/store/update |
| attendanceTypes | 1 شيفت, 2 حصص | employees.employees.index/show/store/update |
| employeeStatuses | 0 غير نشط, 1 نشط | employees.employees.index/show/update |
| jobStatuses | 0 غير نشط, 1 نشط | employees.jobs.index/show/update |
| roles (existing) | active web Role id/name | identity.users.create/update (existing contract) |

Static labels localized through module enums/translation. No separate users or trainer selector now, no per-provider cap/server-side search/pagination, no new provider permissions. Current state rechecked at save. Inactive retained values displayed from detail, not active selector injection. These exact purpose allowlists and search bound are simple proposed defaults for written spec review, not yet registered.

## 8. Transactions, errors and operational constraints

Every mutation uses real DB constraints and fresh authorization inside consistent locking, shared manager-row mutex with Identity, stable lock order for related job/employee/user rows; no outer nested independent Identity commit. Account create + employee linkage, employee name + projection, status + credential generation/session invalidation are atomic. Protect job assign vs stop/delete, duplicate employee phone, duplicate account creation, employee delete vs account creation, account create/enable vs employee stop, linked name vs account edit, manager/role revocation vs employee/credential mutation. One committed winner or safe rejected/rolled-back outcome; do not retry unknown commit. Reuse actual Identity/People mutation patterns, not direct privilege writes or blanket exception mapping. Normal CRUD not blanket Idempotency-Key; duplicate account protected by locked current link and unique constraints. After unknown outcome, refresh actual state before any retry. No new idempotency table. Exact lock wait/transaction/fault details in plan.

| Status | Outcome |
|---|---|
| 400 | Malformed request |
| 401 | Unauthenticated/expired session per existing transport |
| 403 | Capability denied, forbidden founder/self reset, CSRF-origin scope as existing |
| 404 | Missing record or concealed target scope |
| 409 | Job referenced; employee linked/protected; account already present; inactive employee account creation/activation; last viable admin loss; existing known business conflict |
| 419 | Laravel CSRF mismatch |
| 422 | Invalid fields/query/image, known duplicate name/phone/username/email, invalid role/job assignment, unknown Select |
| 429 | Existing applicable throttling |
| 500 | Unexpected technical failure, safe generic response |
| 503 | Confirmed temporary DB/lock/uncertain outcome per existing reviewed error policy |

ApiResponse failure success=false,message,errors only, safe Arabic translation keys; camelCase field errors, optional errors.code for business conflicts, no top-level code/raw SQL/stack/private path/hash. Request ID retained; no raw credential/image/private request logging. No central audit claim: deferred Audit remains separate, release gate for sensitive administration as previously approved. No live migration/provisioning/deployment/hosting changes.

## 9. Acceptance Criteria — 20/20 backend Passed on verified implementation head

| ID | Criterion | Evidence status |
|---|---|---|
| AC01 | Job CRUD incl detail, unique trimmed name, default active, full update, duplicate race 422, exact Resource | Passed (verified implementation head) |
| AC02 | Stop/delete linked job rejected incl inactive employees; real FK and assign-vs-stop/delete race; reactivation valid | Passed (verified implementation head) |
| AC03 | Employee created with no login/contract, active default, minimal new id, no hidden user creation | Passed (verified implementation head) |
| AC04 | Required fields and enum/job eligibility; nullable unique 11-digit phone with leading zeros and multiple NULLs; strict payload/transport, invalid status/fields rejected | Passed (verified implementation head) |
| AC05 | Photo upload/replace/remove, all three formats/limits/metadata/retention/conflicts, known failure and safe cleanup including uncertain commit | Passed (verified implementation head) |
| AC06 | List/detail photo URL/null, actual direct static serving with no custom image API, other private storage remains inaccessible, safe path/name/no execution, backup/restore fixture | Passed (verified implementation head) |
| AC07 | Create/edit account through saved employee; exact Username/email/password/role rules, optional reset/session behavior, no duplicate personal fields, one Role | Passed (verified implementation head) |
| AC08 | Duplicate account creation, create vs delete/stop, true overlapping MySQL sessions; no second account or orphan on rejection | Passed (verified implementation head) |
| AC09 | Synchronized employee/User name atomically under concurrent updates; name-only projection does not change credentials/grants | Passed (verified implementation head) |
| AC10 | Stop employee + active login/session revocation, both permissions fresh at lock; failure rollback, self-session behavior | Passed (verified implementation head) |
| AC11 | Employee reactivation does not re-enable login; no create/enable inactive employee; account-only stop permitted | Passed (verified implementation head) |
| AC12 | Founder standalone protections, retire/restrict legacy routes, no bypass, nine-essential viability including custom-role and races, safe provisioning/fresh bootstrap/upgrade gates | Passed (verified implementation head) |
| AC13 | Conditional unused employee delete, blocked linked employee/User deletion/unlink, real current FK and deferred downstream reference obligations, photo cleanup | Passed (verified implementation head) |
| AC14 | All independent capabilities, authorized account projection/omission, no target enumeration, fresh auth/CSRF/credential privacy; Manager-only reviewed default grants, no reseed restoration | Passed (verified implementation head) |
| AC15 | Jobs/employee search/filter/sort/pagination, literal LIKE and deterministic ordering, exact list/detail and nulls, no extra data | Passed (verified implementation head) |
| AC16 | Four Select providers + existing roles, authorized all keys before reads, valid labels/values/order/empty output, unknown and mixed forbidden batch, full eligible options | Passed (verified implementation head) |
| AC17 | Real MySQL constraint/collation/lock ordering and concurrent Job/Employee/Identity/Role/access races; no stale grants or deadlock partial writes | Passed (verified implementation head) |
| AC18 | Fault injection: create-link/name/status/session/role/photo/provision rollback, unknown commit handling, no orphan/corrupt references or unsafe repeat | Passed (verified implementation head) |
| AC19 | Guarded representative data performance, query counts/no N+1, actual EXPLAIN and lock/Select/image costs; no production SLA claim | Passed (verified implementation head) |
| AC20 | Full locked Composer/Pint/PHPUnit/module/scope/native HTTP/route-cache regression with intentional Identity supersession verified, two new tables and expected route/catalogue/provider counts, populated forward migration, no unrelated changes | Passed (verified implementation head) |

## 10. Review gates

This file records the approved behavior and the verified backend implementation. Acceptance status refers to the exact tested implementation head below, not the new evidence-only head or production readiness. Technical plan must verify actual installed code/versions, schema and public file serving, bounded photo lifecycle, canonical shared Identity mutation extraction, permissions and catalogue/bootstrap/upgrade ordering, true MySQL/native HTTP tests, performance and CI, and exact regression changes. Confirm actual downstream history protection at owning features. Approve written spec, plan and tasks separately; explicit docs PR merge and separate feature implementation approval; no production access.


### Verified acceptance evidence — 2026-11-30

Verified implementation head (not the subsequent evidence-only commit): `56b6fe6bb888e1c3a92d2791acf165cc401703c4`, tree `7deea025168feca7183f78c8776039d8bffa31b3`, unchanged develop `447c2e7112610a9eefc940461f7ad51d4b65902d`; CI-tested merge ref `5c8c230f3b9c509ba90023ad6ed4bb1bae0af5c0` has that exact tree. [CI 46416355071](https://github.com/m-hassan00096/kids-area-api/actions/runs/46416355071) all five jobs completed successfully: Foundation 141839920868, Employees 141839920513, Family 141839920774, Customer 141839920835, Activity 141839920780. Foundation 482 PHPUnit tests / 58,443 assertions; Pint 419 files; Composer strict validation/platform/audit passed (no security advisories).

Each AC below is Passed for the verified implementation head, with the explicit backend/release boundary. All cited test classes ran in the Employees job 141839920513 unless an existing regression/full-CI job is identified. Class names refer to `tests/Feature/` and preflight scripts to `tests/Support/` at the verified head. Full logs remain linked above. No test result is asserted for a queued/new documentation head.

| AC | Actual evidence |
|---|---|
| AC01 | EmployeeActionsTest (actual Job Actions, CRUD and conflicts), EmployeeApiHttpTest (exact Arabic envelopes and resources), EmployeeRaceHttpTest (real duplicate name), EmployeeSchemaTest. |
| AC02 | EmployeeActionsTest, EmployeeApiHttpTest (inactive references and reactivation), EmployeeRaceHttpTest (assign vs stop/delete), EmployeeSchemaTest (restrict FK). |
| AC03 | EmployeeApiHttpTest (201 exact minimal ID; no User created), EmployeeActionsTest, EmployeeSchemaTest (defaults). |
| AC04 | EmployeeInputTest (native input/transport), EmployeeActionsTest, EmployeeApiHttpTest (validation), EmployeeSchemaTest (phone constraints/multiple NULL), EmployeeRaceHttpTest. |
| AC05 | EmployeeActionsTest, EmployeePhotoInfrastructureTest, EmployeeInputTest, EmployeeApiHttpTest (multipart), EmployeeRaceHttpTest (replace/replace and replace/delete), existing private-image regressions. |
| AC06 | EmployeePhotoInfrastructureTest (native static HTTP, exact bytes, safe keys/paths, private isolation, synthetic restore), employee-static-preflight.php (isolated serving), EmployeeApiHttpTest (URL/null, no photo route), EmployeeRaceHttpTest. Host-specific script disabling/nosniff remain release gates; no hosting verification claimed. |
| AC07 | EmployeeApiHttpTest (account lifecycle and exact credentials/role anomaly/reset), EmployeeInputTest, EmployeeMutationBoundaryTest, EmployeeFaultHttpTest; existing User regression. |
| AC08 | EmployeeRaceHttpTest (independent connections, duplicate account/create vs delete/stop, competing credentials), EmployeeFaultHttpTest (link rollback, unknown commit, no replay), EmployeeApiHttpTest. |
| AC09 | EmployeeActionsTest (name sync), EmployeeRaceHttpTest (rename/edit ordering), EmployeeMutationBoundaryTest, EmployeeFaultHttpTest. |
| AC10 | EmployeeActionsTest (dual permission/self-session), EmployeeMutationBoundaryTest, EmployeeApiHttpTest (auth_version and sessions), EmployeeRaceHttpTest, EmployeeFaultHttpTest (rollback). |
| AC11 | EmployeeApiHttpTest (inactive create/enable blocked, reactivation does not enable account, independent account disable), EmployeeActionsTest, EmployeeRaceHttpTest. |
| AC12 | EmployeeProvisioningTest (nine essentials, fresh/upgrade, custom path, unsafe upgrade/rollback), IdentityConcurrencyTest, EmployeeApiHttpTest (retired/founder-only routes), EmployeeAuthorizationHttpTest, EmployeeRaceHttpTest, IdentityScopeTest before/after cache. |
| AC13 | EmployeeActionsTest, EmployeeApiHttpTest (linked rejection/unlinked deletion), EmployeeSchemaTest (restrict FK), EmployeeRaceHttpTest (delete interleavings and photo cleanup). Future contract/attendance/history reference protection stays with owning features. |
| AC14 | EmployeeAuthorizationHttpTest (independent capabilities, native CSRF, deny before reads), EmployeeApiHttpTest (projection/omission), EmployeeProvisioningTest, IdentityConcurrencyTest (revocation/replay), EmployeeRaceHttpTest, EmployeeFaultHttpTest (redaction). |
| AC15 | EmployeeApiHttpTest (literal search, deterministic sort, paging, exact list/detail, no extra fields), EmployeeInputTest, EmployeePerformanceTest. |
| AC16 | EmployeeApiHttpTest (four providers + roles, full options and invalid/denied batches), EmployeeAuthorizationHttpTest (OR matrix and read count), SelectRegistryProviderTest, EmployeePerformanceTest. |
| AC17 | employee-catalogue-preflight.php (33 negative SQL outcomes, 11 collation pairs, 7 literal search cases), EmployeeSchemaTest, EmployeeMutationBoundaryTest, EmployeeRaceHttpTest, EmployeeFaultHttpTest (actual 1213/1205). |
| AC18 | EmployeeFaultHttpTest, EmployeeActionsTest, EmployeeMutationBoundaryTest, EmployeeProvisioningTest, EmployeePhotoInfrastructureTest, EmployeeRaceHttpTest; known rollback, unknown commit retention, no blind retry; private image and role/session regressions. |
| AC19 | EmployeePerformanceTest (5 tests/11,452 assertions; guarded 200/500/2,000/10,000 scales; 14 read/9 write cases, EXPLAIN, 3 samples/case and 3 contention pairs/scale; loopback static image timings). |
| AC20 | All five jobs above; Foundation 482/58,443 and Pint419; Composer validate/platform/audit, module/scope, nonzero discovery and route-cache checks, EmployeeForwardMigrationTest (13 historical + 2 new), actual 46 routes, 37 definitions, 15 providers, nine essentials; exact base/head and tested merge tree comparison, changed-patch review. |

**Scope and remaining release/readiness gates:** All backend evidence is from the guarded disposable CI environment, not production. T39/T40 are closed by the verified PR #23 final CI and explicitly authorized merge; see current status and closure above. Actual hosting no-script-execution/nosniff/static serving, legacy-account inventory/resolution, deployment and consistent daily DB/private/public-file backups and operational restore, and deferred Audit/downstream reference gates remain separate. F02 is separately reviewed; no implementation authorization implied.
