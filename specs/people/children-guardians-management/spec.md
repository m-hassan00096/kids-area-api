# People Feature 02 — Children & Guardians Management

> Status: F02 Children & Guardians Management merged and verified in [PR #21](https://github.com/m-hassan00096/kids-area-api/pull/21) at develop `a355c8dc1ca2ec82b3deb6a3d5d74abd0751ffc2` on 2026-11-29T18:04:50Z. Exact reviewed head `4b023a10be469d0b56a47bea3be8b58e43afe59d`, identical reviewed/merged tree `59c5c6d56ec4c77d237cb2fb3edd7714cdf57b8b`, [CI 46267040288](https://github.com/m-hassan00096/kids-area-api/actions/runs/46267040288) all four jobs successful (Foundation 141359211774, Family 141359212070, Customer 141359211965, Activity 141359212117); 415 PHPUnit tests / 42,588 assertions, Pint 334 files, 37 routes before/after route cache. 41/41 tasks and 28/28 applicable backend ACs Passed. Exact merge parents old develop `4ab04873d2df08970e863b3b06cee132517646f2` and tested feature head; explicit user approval recorded in PR. No separate post-merge test run asserted, no production operation. This is factual closure from the verified PR, recorded in the next documentation-only review.
> Baseline: develop `2a95f7ccae3699a776ca4ad6aaa6177efdef81ec`, merged [PR #19](https://github.com/m-hassan00096/kids-area-api/pull/19); [CI 46184021660](https://github.com/m-hassan00096/kids-area-api/actions/runs/46184021660) verified on its identical final feature tree. No other feature in scope.
> Sources: [People reference](../../../docs/03-modules/people.md), [Overview](../../../docs/00-overview/project-overview.md), [Architecture](../../../docs/01-architecture/backend-architecture.md), [API](../../../docs/02-standards/api-standards.md), [Database](../../../docs/02-standards/database-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Localization](../../../docs/02-standards/localization-standards.md), [Code](../../../docs/02-standards/code-standards.md), [Errors](../../../docs/02-standards/error-handling-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md), [Core Select Registry](../../foundation/select-registry-simplification/spec.md), [merged Customers F01](../customers-management/spec.md).

## 1. Goal, ownership and scope

Staff-only, one location. Children are the entry point; no independent Guardian management screen, list/detail/create/delete API, parent login, child code, family account, customer/guardian matching, or extra entity. Register a child before or without a subscription. Each child has exactly one current guardian; one guardian can have zero or many children. A Guardian remains when the last child is removed or reassociated. Customer F01 remains independent, including its already implemented public and database field `mobile`. **F02 Guardian public and database field is `phone`, not `mobile`.** No cross-table uniqueness or automatic merging; the same contact number may exist in Customers, Guardians and Identity independently. No changes to Customer behavior, Sessions, POS, Activities contracts or other completed features except compatible shared integration required by F02.

Scope: exactly two new People domain tables, four integer-backed enums, ten new API route entries (including read-only photo), nine new capabilities and five Select providers. No new package, speculative table, general audit, relationship history, subscription/payment/attendance implementation, frontend implementation, public image access, or guardian deletion. Existing downstream enrollment rights and historical finance/payer evidence belong to their owning features; do not alter them implicitly.

## 2. R01 / R07 — Data and validation

These are agreed logical fields and validation limits; exact MySQL DDL, constraint names, charset/collation, migration suffixes, indexes and image reference representation are technical-plan gates. Use unsigned BIGINT primary and FK types, InnoDB and UTC timestamps.

| Entity | Field (DB) | Public field | Logical type / rule |
|---|---|---|---|
| Guardian | id | id | Generated unsigned BIGINT PK |
| Guardian | name | name | Required nonblank UTF-8 string, 1–255 characters after trim |
| Guardian | phone | phone | Required string, exactly 11 ASCII digits after trim, UNIQUE including inactive, leading zero retained |
| Guardian | address | address | Nullable string, up to 500 characters |
| Guardian | is_active | isActive | Unsigned tiny integer enum, default 1; only dedicated status command writes |
| Guardian | created_at / updated_at | not exposed | UTC timestamps |
| Child | id | id | Generated unsigned BIGINT PK |
| Child | guardian_id | guardianId / guardian | Required FK guardians.id, RESTRICT; stable ID |
| Child | name | name | Required nonblank UTF-8 string, 1–255 characters after trim |
| Child | gender | gender | Required integer enum 1/2 |
| Child | birth_date | birthDate | Nullable DATE, valid YYYY-MM-DD, not after current Egypt calendar date |
| Child | relationship | relationship | Nullable integer enum 1–11, relation of current Guardian to Child |
| Child | photo_path | hasPhoto | Nullable private generated reference, proposed VARCHAR(255); never expose path |
| Child | notes | notes | Nullable TEXT, up to 2,000 characters, one field including any health notes |
| Child | is_active | isActive | Unsigned tiny integer enum, default 1; only dedicated status command writes |
| Child | created_at / updated_at | not exposed | UTC timestamps |

- Trim edge whitespace; optional blank text -> null, required blank -> 422. No numeric JSON coercion for phone or names, Unicode/Arabic digits, phone punctuation, international prefix or inferred leading zero. Unknown fields, server-managed fields and nested unknown Guardian fields fail 422. Exact multipart textual normalization is reviewed in the technical plan, not general JSON coercion.
- Guardian name and Child name across different Guardians may repeat. Child uniqueness is scoped by real UNIQUE(guardian_id, name), including inactive Children, independent of birth date or gender. No pre-read as the sole uniqueness authority. Guardian phone unique including inactive; unchanged own phone accepted on update. FK prevents dangling links or cascading guardian deletion. MySQL CHECK constraints enforce permitted enums and other representable invariants. Unique nullable photo_path prevents two children sharing the same generated reference and permits multiple NULLs; exact DDL in plan.
- Proposed name collation utf8mb4_unicode_ci, **subject to real MySQL 8 Arabic/English equality tests and technical review** (case, accent, diacritics, whitespace). Never silently change a name equality rule to match an existing feature or weaken the uniqueness constraint. Exact valid date storage range also follows verified MySQL DATE support; no invented minimum age/maximum age business rule.
- Age is computed in completed years using the Egypt local calendar date; null birthDate -> null age. Never persist age or infer an unknown birth date.
- Full PUT ordinary data semantics: required fields present; omitted or null optional ordinary fields clear. Photo is the explicit retain-by-omission exception. No change of isActive, guardianId, nested guardian, id, timestamps or photoPath through ordinary data fields.
- No extra phone, email, ID number, guardian notes, stored age, photo BLOB, copied Guardian contact columns, soft delete or business timestamp beyond the above.

### Enums

| Enum | Cases / integer values | Arabic labels |
|---|---|---|
| ChildGender | MALE=1, FEMALE=2 | ذكر، أنثى |
| ChildStatus | INACTIVE=0, ACTIVE=1 | غير نشط، نشط |
| GuardianStatus | INACTIVE=0, ACTIVE=1 | غير نشط، نشط |

Feature-specific exception to the normal boolean active flag: Child and Guardian status are integer-backed enums both at persistence and the F02 API (`isActive` is integer 0/1, not boolean). Use explicit enum cases; no magic numbers or translated values as authority. Other existing modules and Customer F01 are unchanged. Labels come from module-owned Arabic translation keys.

| GuardianRelationship case | Value | Arabic |
|---|---:|---|
| FATHER | 1 | الأب |
| MOTHER | 2 | الأم |
| GRANDFATHER | 3 | الجد |
| GRANDMOTHER | 4 | الجدة |
| BROTHER | 5 | الأخ |
| SISTER | 6 | الأخت |
| PATERNAL_UNCLE | 7 | العم |
| PATERNAL_AUNT | 8 | العمة |
| MATERNAL_UNCLE | 9 | الخال |
| MATERNAL_AUNT | 10 | الخالة |
| OTHER | 11 | أخرى |

Null is permitted for unknown/unspecified relationship; no extra free-text relationship field. Values never reused. Technical enum class/case spelling may be finalized without changing values or labels.

## 3. R02 — Registration, ordinary edit and change of Guardian

### Register Child

POST /api/v1/children. JSON when no file; multipart/form-data for a supplied photo. Business fields `name, gender, birthDate?, relationship?, notes?, guardianId OR guardian, photo?`. Exactly one Guardian input, not both. Guardian object permits only `name, phone, address?`. Logical input examples (synthetic):

```json
{"name":"أحمد محمد","gender":1,"birthDate":"2020-05-15","relationship":1,"guardianId":15,"notes":null}
```
```json
{"name":"أحمد محمد","gender":1,"birthDate":null,"relationship":1,"guardian":{"name":"محمد أحمد","phone":"01000001234","address":"المنصورة"}}
```

Existing Guardian must exist and be active at final write. New Guardian and Child both ACTIVE by default, saved in one database transaction. No automatic match on phone, no hidden overwrite, no orphan new Guardian if Child validation/duplicate/storage/domain operation fails. Existing Guardian never deleted or overwritten by failed registration. 201 and data: []. Refresh list and affected selects after success.

### Edit Child

PUT /api/v1/children/{id}. Full ordinary fields `name, gender, birthDate?, relationship?, notes?`, plus optional photo/removePhoto contract in R06. Correcting relationship to the current Guardian is allowed. Existing inactive Guardian and existing inactive Child can be viewed/edited with ordinary permission; no reassociation or reactivation by ordinary edit. 200 data: [].

### Edit shared Guardian

PUT /api/v1/guardians/{id}. Full fields `name, phone, address?`; independent people.guardians.update; may update inactive Guardian, same phone allowed. No status or Child updates. All linked Child projections reflect new contact details, no copying. UI warns that this is shared information. 200 data: [].

### Change Guardian

PUT /api/v1/children/{id}/guardian. Exactly one `guardianId` or `guardian` object as in registration; optional `relationship` (omitted/null clears). Existing target must be active; new Guardian created ACTIVE atomically with reassociation. No other fields. Separate people.children.change_guardian. Preserve Child ID and status; retain old Guardian even with zero children; no overwrite of existing target; conflict under destination uniqueness -> 409, inactive target -> 409, missing target -> 404. Preserve old agreements, payments, debts, rights; do not move historical payer liabilities or invent a generic history table. 200 data: []. Selecting the same current active Guardian succeeds (relationship-only update if changed, otherwise no-op); an inactive target is rejected even if already current. Ordinary Child edit remains available to correct relationship while preserving an inactive Guardian.

## 4. R03 — Status and deletion

| Route | Payload | Rules |
|---|---|---|
| PUT /api/v1/children/{id}/status | {"isActive":0} or {"isActive":1} | independent ChildStatus, idempotent same-state success, no implicit Guardian change |
| PUT /api/v1/guardians/{id}/status | same | independent GuardianStatus, no cascade to Children |
| DELETE /api/v1/children/{id} | no business payload | conditional hard delete only when no protected operational/financial/historical reference; cleanup photo safely; retain Guardian |

A new Child registration or reassociation cannot target an inactive Guardian. Both Child and Guardian must be active for future new subscriptions and renewal; enforcement belongs to those future owning features. Deactivation does not cancel existing rights, alter current subscriptions, rewrite agreements, erase balances, or prohibit otherwise authorized attendance/makeup/collection automatically. Existing data remains viewable/editable with the appropriate permission; reactivation allowed. Retained inactive records still participate in uniqueness. F02 alone must not create dummy subscription/attendance/financial tables for delete tests. Protect real downstream references with restrictive FKs and domain checks as those features are added. Status itself is not proof of safe deletion. No Guardian delete route, permission, cascade or GC of unlinked Guardians. No production data deletion authorized by this spec.

## 5. R04 — API and resources

All routes under /api/v1. Stateful Sanctum, CSRF, active staff/role/session, explicit permissions, existing ApiResponse/ApiErrors, Arabic messages, camelCase API, snake_case storage, valid positive IDs, no extra routes. Authorize before domain lookup. Error envelope success=false, message, errors; no data, top-level code, raw values, SQL or stack. Successful JSON GET message empty. Create 201, other mutations 200, all mutation data: []. Photo GET success is bytes, not JSON. No separate guardian show/index/store/delete or photo mutation routes.

| Method | Path | Capability (see R05) | Result |
|---|---|---|---|
| GET | /children | people.children.index | 200 paginated list |
| GET | /children/{id} | people.children.show | 200 detail |
| POST | /children | people.children.store | 201 [] |
| PUT | /children/{id} | people.children.update | 200 [] |
| DELETE | /children/{id} | people.children.delete | 200 [] |
| PUT | /children/{id}/status | people.children.change_status | 200 [] |
| PUT | /children/{id}/guardian | people.children.change_guardian | 200 [] |
| PUT | /guardians/{id} | people.guardians.update | 200 [] |
| PUT | /guardians/{id}/status | people.guardians.change_status | 200 [] |
| GET | /children/{id}/photo | people.children.show | 200 private image bytes |

### Index

GET /api/v1/children?page=1&perPage=15&filter[search]=...&filter[isActive]=1&filter[gender]=1&filter[guardianId]=15&sort=-id

Exact envelope example (synthetic):
```json
{"success":true,"message":"","data":{"items":[{"id":7,"name":"أحمد محمد","gender":1,"age":6,"isActive":1,"guardian":{"id":15,"name":"محمد أحمد","phone":"01000001234","isActive":1}}],"pagination":{"total":68,"currentPage":1,"perPage":15,"lastPage":5}}}
```

Use installed Spatie Query Builder. Default page=1, perPage=15, positive integers only; valid perPage above 100 clamped to 100 BEFORE query. Invalid values -> 422. Empty items [] with valid pagination. No raw Laravel links/meta. Count necessary for ordinary pagination only. Default newest id DESC; approved sorts id/-id/name/-name, stable id ASC tie-break for equal name (including name DESC). No unapproved includes/sparse fields. Search one bounded, trimmed text term (max 100 characters; blank after trim means no search), literal partial match across child name OR guardian name OR guardian phone, grouped within other exact filters. Escape SQL LIKE wildcard characters and use bound parameters; no arbitrary SQL. Filters isActive (0/1 child status), gender (1/2), guardianId (positive ID). Default includes active/inactive; filter may target retained inactive Guardian; no N+1. Invalid/unknown fields/filter/sort/include -> safe 422. No notes, address, birthDate, hasPhoto, image bytes/path, or timestamps in list. No separate table counts beyond pagination.

### Detail

GET /api/v1/children/{id}, authorized active/inactive Child and current Guardian. Exact minimal projection:
```json
{"success":true,"message":"","data":{"id":7,"name":"أحمد محمد","gender":1,"birthDate":"2020-05-15","age":6,"relationship":1,"notes":"ملاحظات تجريبية","isActive":1,"hasPhoto":true,"guardian":{"id":15,"name":"محمد أحمد","phone":"01000001234","address":"المنصورة","isActive":1}}}
```
Date YYYY-MM-DD or null, computed age or null, relationship integer/null, hasPhoto boolean, enum values integer. No internal path, timestamps, related history or unauthorized fields. This is not an independent guardian detail API.

### Business conflicts

| HTTP | errors.code | Arabic message proposal |
|---|---|---|
| 409 | GUARDIAN_PHONE_ALREADY_EXISTS | رقم تليفون ولي الأمر مسجل بالفعل. |
| 409 | CHILD_NAME_ALREADY_EXISTS | اسم الطفل مسجل بالفعل لنفس ولي الأمر. |
| 409 | GUARDIAN_INACTIVE | ولي الأمر غير نشط. |
| 409 | CHILD_HAS_DEPENDENCIES | لا يمكن حذف الطفل لوجود ارتباطات مسجلة. |

Use existing safe global error mapping (400 malformed JSON, 401 unauthenticated, 403 denied, 404 missing, 419 CSRF, 422 validation, 429 rate-limited if applicable, safe 500 unexpected, 503 lock timeout/deadlock/uncertain outcome following current mutation pattern). Only proven named relevant constraint failures map to corresponding duplicate/dependency 409; never blanket SQL mapping. Arabic mutation messages from module translation keys, including create "تم تسجيل الطفل بنجاح."; exact other wording at plan review. No blind replay after unknown outcome, no blanket new idempotency table.

## 6. R05 — Permissions and selects

Nine independent capabilities, no new Guardian store/show/index/delete or photo capability. Initial grants only for designated defaults via reviewed additive catalogue provisioning; no role-name bypass, no ordinary reseed restoring revoked grants; six essential Identity capabilities unchanged. Existing 18 -> 27 catalogue entries.

| Key | Arabic alias | Manager | Reception |
|---|---|---|---|
| people.children.index | عرض قائمة الأطفال | yes | yes |
| people.children.show | عرض تفاصيل الطفل | yes | yes |
| people.children.store | تسجيل طفل | yes | yes |
| people.children.update | تعديل بيانات الطفل | yes | yes |
| people.children.delete | حذف طفل | yes | no |
| people.children.change_status | تغيير حالة الطفل | yes | no |
| people.children.change_guardian | تغيير ولي أمر الطفل | yes | no |
| people.guardians.update | تعديل بيانات ولي الأمر | yes | yes |
| people.guardians.change_status | تغيير حالة ولي الأمر | yes | no |

Child store/change_guardian includes new Guardian creation only within that command. No implicit show/update/status permission or automatic role escalation; assignment-only access does not grant detail/address/notes/photo read. Custom roles and live revocation supported. Fresh authority and state at mutation boundary. No data read/write when denied; no user or child/guardian PII in diagnostics.

Add exactly five Select keys to existing six. GET /api/v1/selects?selects=guardians,genders,guardianRelationships. Keep shared Core 1–5 distinct keys per request, full authorized options, all providers authorized before any option reads, invalid request -> 422, any unauthorized key -> 403 whole request; no partial results, extra parameters, server search, pagination, cap, count or metadata.

| Key | Eligible values / ordering | Required capability (OR, any listed) |
|---|---|---|
| guardians | all active Guardians, including no children, numeric id, label "Name - Phone", name ASC/id ASC | children.store OR children.change_guardian |
| childFilterGuardians | Guardians with at least one Child regardless of either status, one option per Guardian, same label/order; no unused Guardians | children.index |
| genders | enum integers 1,2; Arabic labels | children.index OR children.store OR children.update OR children.show |
| guardianRelationships | enum integers 1–11; Arabic labels | children.store OR children.update OR children.change_guardian OR children.show |
| peopleStatuses | enum integers 1,0; Arabic labels نشط، غير نشط | children.index OR children.change_status OR guardians.change_status OR children.show |

All abbreviated capabilities in the table carry `people.` prefix. Registry shape exactly data array of objects {label: technical key, options:[{value,label}]}; empty options []. No DB option lookup for enum providers; authorization itself may use existing staff context. Refresh after mutations; inactive current selection displayed by detail not by bypass. Local name/phone search by frontend. Do not add children Select until its actual downstream subscription use and eligibility rules are approved. Total live keys after implementation = 11; batch max remains five.

## 7. R06 — Photo and privacy (revised per user)

**User correction: "لا الصورة دى مع الاضافة و التحديث الخاصة بالطفل مش عايزها api لوحدها".** Photo write is part of POST /children and PUT /children/{id}; no separate POST/PUT/DELETE photo route or capability. GET /children/{id}/photo is read-only under child detail permission. No photo thumbnail/hasPhoto in index, no picture data in selectors or Base64 in JSON.

- Optional single photo, JPEG/PNG/WebP static images, input max 2 MiB, width and height each <=2048, output max 512x512 preserving aspect ratio; verify file bytes/MIME/extension, decode safely and re-encode, strip metadata (including EXIF/geolocation); reject invalid/corrupt/unsupported content. Use existing GD and private filesystem pattern; no added package. No user path or filename as reference; generated unique safe key; no DB BLOB, public URL or public storage symlink. Private child photo namespace separate from Identity avatars.
- Registration may use JSON without image, or native multipart/form-data with optional photo file and the same logical child/Guardian fields (nested guardian[name], guardian[phone], guardian[address]). Update without photo or JSON photo:null retains existing image; new file replaces; explicit optional boolean removePhoto=true clears; new file plus removePhoto=true -> 422. removePhoto not accepted on create or separate commands. No photoPath/string/base64 field injection. PHP 8.2 multipart update uses native POST with parsed multipart body _method=PUT solely on /api/v1/children/{id}, following Identity's existing restricted transport pattern; logical route remains PUT with identical staff authorization/CSRF. No header/query/JSON override or other People command override, no new POST route. JSON nonfile PUT remains supported; exact normalization in plan.
- Prepare/verify uniquely staged candidate before DB transaction. If storage fails before write, no Child or new Guardian persists. Within transaction recheck live authority/target, update reference atomically with child data. Confirmed commit -> retain new, clean obsolete unreferenced old; confirmed rollback -> retain previous, clean unreferenced candidate; uncertain outcome -> retain potentially referenced files, no automatic replay or blind deletion. Verify references on primary before removal. Child delete/photo clear follow same safety. Cleanup failure after proven commit is sanitized warning, not false rollback; crash may leave orphan file; reviewed recovery/cleanup policy in plan, no automatic new job/cron or unapproved destructive purge.
- GET photo authorizes before data/file access, returns validated actual image bytes with appropriate Content-Type, private no-store and nosniff. No public path/link or cross-record read; missing Child or null photo returns 404; unchanged missing/corrupt referenced file is a safe internal error, with one authoritative re-read if replacement/removal races the read. Preserve privacy on denied/fault reads and races. Use synthetic fixtures only. No raw names/phones/notes/address/paths/photos/request bodies/SQL bindings in logs, exception traces, flashed input or query diagnostics. Query privacy and event suppression/restoration tested; narrow projection plus active staff session/CSRF. File/database backups and recovery discussed in plan; no live access or operations.

## 8. R07 — Acceptance criteria

Focused evidence from CI 46266206717 Family job 141356627901 and earlier schema CI 46256801573 reconciles 26/28 criteria. AC19 and AC28 remain pending as documented in tasks.md; this is not production release readiness. These 28 criteria define functional and safety evidence; real native HTTP and real guarded MySQL 8 tests required where appropriate, not mocked-only integrity evidence. Future owning-module behavior is a stated integration obligation, not a currently implemented subscription/attendance/payment test.

| ID | Criterion | Status |
|---|---|---|
| AC01 | Register Child with an existing active Guardian; required fields, defaults, 201 minimal response. | Passed — focused CI 46266206717 (F02 scope) |
| AC02 | Register new Guardian and Child atomically; both ACTIVE; correct relation. | Passed — focused CI 46266206717 (F02 scope) |
| AC03 | Invalid/duplicate/storage/domain failure leaves no new orphan Guardian or partial row. Existing Guardian preserved. | Passed — focused CI 46266206717 (F02 scope) |
| AC04 | Required/optional fields, normalization, lengths, 11 ASCII phone, integer enums, valid date, unknown/nested field and transport rejection. | Passed — focused CI 46266206717 (F02 scope) |
| AC05 | Guardian phone unique including inactive; same own phone accepted; known conflict 409. | Passed — focused CI 46266206717 (F02 scope) |
| AC06 | Child name unique per Guardian including inactive, create/rename conflicts 409. | Passed — focused CI 46266206717 (F02 scope) |
| AC07 | Same Child name different Guardian valid; same phone independently in Customers and Guardians valid. | Passed — focused CI 46266206717 (F02 scope) |
| AC08 | Actual MySQL FK RESTRICT/unique/CHECK, casts, default values and schema verification; exact collation behavior. | Passed — guarded CI 46256801573 |
| AC09 | Child ordinary update changes only approved fields, preserves Guardian/status, optional full PUT null and explicit photo rules. | Passed — focused CI 46266206717 (F02 scope) |
| AC10 | Shared Guardian edit updates authorized projections for siblings, no duplicated contact data or status change. | Passed — focused CI 46266206717 (F02 scope) |
| AC11 | Change to existing active/new Guardian atomically, stable Child ID, relationship replaced, previous Guardian retained. | Passed — focused CI 46266206717 (F02 scope) |
| AC12 | Duplicate name under destination/inactive/missing destination rejected without partial writes. | Passed — focused CI 46266206717 (F02 scope) |
| AC13 | Independent status changes/reactivation and repeated same-state success, no cascade. | Passed — focused CI 46266206717 (F02 scope) |
| AC14 | Inactive Guardian blocks new association; document future subscription eligibility for either inactive flag without implementing downstream feature. | Passed — focused CI 46266206717 (F02 scope) |
| AC15 | Authorized unused Child hard delete, keep Guardian, safe image cleanup. | Passed — focused CI 46266206717 (F02 scope) |
| AC16 | Protected real references restrict delete when present; future owners add FK/guard/test when introduced, no fake business tables; Guardian never deleted by F02. | Passed — focused CI 46266206717 (F02 scope) |
| AC17 | Literal grouped search, exact filters, stable sorting, pagination default/clamp/rejections, bounded count and no N+1. | Passed — focused CI 46266206717 (F02 scope) |
| AC18 | Exact minimal list/detail/response fields, computed age/null, no unapproved route/operation. | Passed — focused CI 46266206717 (F02 scope) |
| AC19 | All five providers return complete eligible authorized options, correct order/value/labels/null/empty behavior and enum values. | Passed — exact-head CI 46267040288, native empty authorized options and denied mixed batches |
| AC20 | Shared Core max five distinct keys and all-or-nothing authorization; mixed denied provider no option reads; previous six unaffected. | Passed — focused CI 46266206717 (F02 scope) |
| AC21 | Independent nine permissions, exact additive 27 catalogue, default/custom role grants, fresh authority, safe one-time upgrade/rerun. | Passed — focused CI 46266206717 (F02 scope) |
| AC22 | Denied/expired/revoked/disabled access rejected before domain reads/writes; native CSRF/method admission. | Passed — focused CI 46266206717 (F02 scope) |
| AC23 | Optional photo create, ordinary update keep/replace/explicit remove; conflict invalid, no separate write endpoint. | Passed — focused CI 46266206717 (F02 scope) |
| AC24 | Private authorized photo GET, no path/notes/private data in list/select/errors/logs, no public exposure. | Passed — focused CI 46266206717 (F02 scope) |
| AC25 | Native concurrent create/rename/reassociate/phone duplicate, Guardian deactivation and live permission changes; safe final state. | Passed — focused CI 46266206717 (F02 scope) |
| AC26 | Known rollback, native timeout/deadlock, unknown commit/postcommit outcome, no blind retry or false success; actual DB effects. | Passed — focused CI 46266206717 (F02 scope) |
| AC27 | Storage/normalization/cleanup failure, race and uncertain outcome; no removal of referenced file; preserve recoverability. | Passed — focused CI 46266206717 (F02 scope) |
| AC28 | Four-scale performance, full existing regression/Pint/Composer/module/scope/route cache and exact-head CI; no production SLA. | Passed — exact-head CI 46267040288 all four jobs; T38–T40 evidence |

## 9. Verification boundaries

Benchmark synthetic 200/500/2,000/10,000 children (realistic varied guardian distribution, active/inactive, Arabic/English names, nullable birth/notes as appropriate); index default/search/filter/sort/page, detail, data-backed selectors, writes/locks and bounded image processing. Measure elapsed samples, domain vs total HTTP query counts, actual returned rows, response bytes, PHP peak memory, EXPLAIN, lock waits and relevant image processing costs. No N+1, no speculative cache/index; necessary unique/FK and measured query-specific indexes considered in plan. No production load/latency/SLA claim. Guarded MySQL fixture, forward preservation of merged 11 migrations and existing data/18 permissions/markers, exact actual scope and CI; no destructive production work. Tests on new spec-only branch would prove baseline only, not F02. Exact additional DDL, provision marker/command, image normalization/refactoring, concurrency lock order and tests in separate plan.

## 10. Technical review closure and remaining evidence

TP01–TP10 conversation review completed. The [technical plan](plan.md) records exact proposed DDL, locking/transaction/outcome policy, image handling, native multipart transport, additive provisioning, query/read consistency, privacy and verification design. The following previous open items were resolved in discussion:
- Same active current Guardian re-selection succeeds with relationship correction/no-op; inactive target rejected; ordinary edit can preserve inactive Guardian.
- Photo absent or JSON null retains existing image; removePhoto=true is explicit removal, file plus true rejected. Missing record/no photo ->404; unchanged invalid/missing stored file -> safe 500. Photo writes integrated in Child POST/PUT; read-only authorized GET remains.
- Native multipart fields incl nested Guardian, restricted parsed POST _method=PUT for ordinary Child update only; no global override or separate route. JSON scalar typing strict.
- Blank trimmed search ignored; name sort stable id ASC tie-break; enum Selects also permitted for child.show-only roles (no Guardian data/extra write grants). Unique nullable photo reference, independent status enums, no added business tables.
- Real MySQL name collation/DDL/date behavior, exact storage and native parsing, query budgets and performance, concurrency, rollback, CI and operational backup checks require actual evidence. Section 12 of plan records implementation details included in the written-plan review (date lower bound/optional blank tokens/leap-day handling, detail snapshot and safe cache headers, external stale-association rejection, implementation factoring). Actual verification remains pending; do not silently change these details if evidence conflicts.

Current checkpoint: merged and verified; 41/41 tasks, 28/28 applicable ACs Passed. See tasks.md and PR #21 for exact verification and release limitations.
