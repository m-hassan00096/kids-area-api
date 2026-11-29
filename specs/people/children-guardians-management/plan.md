# People F02 — Children & Guardians Management: Technical Plan

> Status: R01–R07 / TP01–TP10 and written plan reviewed in conversation (2026-11-29); user continued with "تمام كمل" to task preparation. [tasks.md](tasks.md) prepared for separate review. Plan section 12 records reviewed implementation details and evidence gates; no F02 runtime files, migrations, grants or tests executed. Documentation merge and implementation approval remain separate.
> Baseline: develop `2a95f7ccae3699a776ca4ad6aaa6177efdef81ec`, merged People F01 PR #19; exact reviewed F01 tree 662adc7153c1b786e25b19f3b4466216d51a14ec, [CI 46184021660](https://github.com/m-hassan00096/kids-area-api/actions/runs/46184021660), 293 tests / 23,124 assertions, 257 Pint files, 27 route entries, 11 applied migrations, 18 registered permission definitions, 6 Select providers. Documentation [PR #20](https://github.com/m-hassan00096/kids-area-api/pull/20) targets develop; starting spec head `02ca97ba6e8bc07c016a0f4532f53da516780e94`.
> Sources: [functional spec](spec.md), [People module reference](../../../docs/03-modules/people.md), [architecture](../../../docs/01-architecture/backend-architecture.md), [standards](../../../docs/02-standards/), [F01 technical plan](../customers-management/plan.md), [Core Select](../../foundation/select-registry-simplification/spec.md) and actual source at the verified baseline. Laravel 12, PHP 8.2, MySQL 8 / InnoDB, nwidart modules, stateful Sanctum, locked Spatie Permission and Query Builder. No new package, production operation or frontend delivery.

## 1. Decision register

| ID | Reviewed direction |
|---|---|
| TP01 | Extend existing People; separate focused Actions, two Models, four Enums, validated requests, projected reads/resources, purpose-specific providers; no new module or generic repository/DTO framework. |
| TP02 | Two forward-only migrations; named FK/UNIQUE/CHECK, ASCII phone and private generated key, composite Guardian/name uniqueness, UNIQUE(photo_path) including multiple NULL; candidate utf8mb4_unicode_ci verified against real MySQL comparisons before use; no redundant/speculative indexes. |
| TP03 | Strict JSON vs native multipart type normalization, allowlists; POST create and restricted multipart POST _method=PUT for the ordinary Child update only. Same logical API, no photo write route; photo null/omission retains, removePhoto boolean clears. |
| TP04 | Seven Actions, one FamilyMutation transaction, shared IdentityMutex/current staff/session recheck, deterministic Guardian then Child locks where needed, one attempt and 5-second InnoDB row-lock timeout, known/unknown outcome handling; same active Guardian re-selection accepted, inactive rejected, last authorized committed full replacement wins. |
| TP05 | Spatie callback filters on validated values, grouped literal child/Guardian search via EXISTS, Eloquent projected eager load, stable id/name sort, blank search ignored, primary read-only repeatable-read list snapshot, 3 domain SELECTs target; detail 2. |
| TP06 | Share neutral image format/normalization code with Identity using compatible wrappers; separate private disk and lifecycle; bounded static JPEG/PNG/WebP normalization, immutable exclusive keys, reference-aware cleanup on known outcomes only, authorized read-only photo GET. |
| TP07 | Nine new People capabilities, manager defaults 9 / reception defaults 5, catalogue 18 -> 27, new one-time marker people.children_guardians.v1, separate reviewed existing-installation command, no routine regrant, preserve six essential Identity capabilities. |
| TP08 | Five new providers, 6 -> 11 total; unchanged Core batch 1–5 distinct keys, all authorized before any options, full minimal uncapped results; child.show may also access three enum providers; no children provider until Subscriptions. |
| TP09 | Reuse ApiResponse/ApiErrors/BusinessException, narrow known SQL mapper, Arabic message keys, privacy suppression for paths/providers, family_outcome and server Request ID, no PII in diagnostics. |
| TP10 | Guarded real MySQL preflight/forward migration, native HTTP, concurrency/fault/photo/authorization/privacy/regression tests; synthetic four-scale measurement; fourth CI job; all applicable acceptance criteria verified before explicit merge. |

Written plan review completed in conversation; section 12 records implementation details included in the reviewed plan and preflight evidence gates. Do not treat proposed class spelling or synthetic performance targets as actual implementation/results.

## 2. TP01 — Module structure and scope

People already has its PSR-4 merge-plugin mapping, module.json, module status and root route inclusion. Reuse all of them; no duplicate /api/v1 prefix, new module or Composer changes. Preserve Customer F01 files and semantics except strictly necessary compatible integration. Add only justified files, following the actual existing module pattern.

```text
Modules/People/
  app/
    Actions/Children/
      CreateChildAction.php
      UpdateChildAction.php
      DeleteChildAction.php
      ChangeChildStatusAction.php
      ChangeChildGuardianAction.php
    Actions/Guardians/
      UpdateGuardianAction.php
      ChangeGuardianStatusAction.php
    Models/{Child,Guardian}.php
    Enums/{ChildGender,ChildStatus,GuardianStatus,GuardianRelationship}.php
    Http/Controllers/{ChildController,GuardianController}.php
    Http/Requests/Children/
      IndexChildRequest.php
      StoreChildRequest.php
      UpdateChildRequest.php
      ChangeChildStatusRequest.php
      ChangeChildGuardianRequest.php
    Http/Requests/Guardians/
      UpdateGuardianRequest.php
      ChangeGuardianStatusRequest.php
    Http/Middleware/{RequireFamilyCapability,NormalizeChildrenInput}.php
    Http/Resources/{ChildListResource,ChildResource}.php
    Queries/{ChildrenIndexQuery,ChildDetailQuery}.php
    Services/Families/{FamilyMutation,FamilyConstraintErrors,ResolveGuardian}.php
    Services/Photos/{ChildPhotoStorage,ChildPhotoLifecycle,ReadChildPhoto}.php
    Services/Select/
      GuardianOptionsProvider.php
      ChildFilterGuardianOptionsProvider.php
      GenderOptionsProvider.php
      GuardianRelationshipOptionsProvider.php
      PeopleStatusOptionsProvider.php
    Support/{ChildInput,GuardianInput,FamilyPermissions}.php
    Providers/PeopleServiceProvider.php             # modify
  database/migrations/
    2026_11_29_000012_create_guardians_table.php
    2026_11_29_000013_create_children_table.php
  routes/api.php                                  # modify
app/Services/Images/{ImageFormat,ImageNormalizer,NormalizedImage}.php
Modules/Identity/app/Services/Avatar/             # narrow compatible processing wrappers
Modules/Identity/app/Actions/ProvisionFamilyCatalogueAction.php
Modules/Identity/app/Actions/SeedIdentityCatalogueAction.php
Modules/Identity/app/Actions/BootstrapManagerAction.php           # extend existing marker prerequisite
Modules/Identity/app/Console/ProvisionFamilyCatalogueCommand.php
Modules/Identity/app/Services/FamilyCatalogueGrants.php
Modules/Identity/app/Support/PermissionCatalogue.php
Modules/Identity/app/Providers/IdentityServiceProvider.php
app/Http/Middleware/{FirstPartyCors,ProtectSensitiveQueries}.php
app/Support/ApiErrors.php
bootstrap/app.php
config/filesystems.php
lang/ar/{people,identity}.php
tests/Feature/                                   # see TP10
tests/Support/                                   # existing guarded native HTTP harness and preflight
.github/workflows/ci.yml
```

Names are a proposed concrete layout, not compulsory empty classes; use exact reviewed responsibilities. Keep seven mutations in their Actions, no write logic in controllers or Resources. ResolveGuardian participates in the caller's outer transaction (no independent transaction or HTTP call). FamilyMutation handles shared security, locks and outcome policy, not a CRUD mirror. Model relationships/casts and explicit attributes only, no status/guardian/photo mass-assignment bypass. Only shared image-processing primitives move into Core; preserve Avatar-facing classes, namespace, signatures and behavior through compatible delegation. No broad refactor of Customer/Activity transaction services or existing permission-grant architecture. Sensitive operations use existing RequestId, ApiResponse, ApiErrors, SensitiveQueryScope, IdentityMutex and CurrentStaffMutation.

## 3. TP02 — Schema, migrations and index design

Use exactly two new People tables; no additional domain or sentinel/idempotency table. Existing `identity_feature_provisions` is reused for a marker row, not a migration. Preserve 11 historical migrations and all existing data. Recheck sequence against actual develop before implementation.

Candidate exact DDL (collation and DDL must pass guarded preflight, below):

```sql
CREATE TABLE guardians (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    phone VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    address VARCHAR(500) NULL DEFAULT NULL,
    is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_guardians_phone (phone),
    CONSTRAINT chk_guardians_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
    CONSTRAINT chk_guardians_phone CHECK (
        CHAR_LENGTH(phone) = 11 AND phone NOT REGEXP '[^0-9]'
    ),
    CONSTRAINT chk_guardians_status CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE children (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    guardian_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL,
    gender TINYINT UNSIGNED NOT NULL,
    birth_date DATE NULL DEFAULT NULL,
    relationship TINYINT UNSIGNED NULL DEFAULT NULL,
    photo_path VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    notes TEXT NULL,
    is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_children_guardian_name (guardian_id, name),
    UNIQUE KEY uq_children_photo_path (photo_path),
    CONSTRAINT fk_children_guardian FOREIGN KEY (guardian_id)
        REFERENCES guardians (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_children_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
    CONSTRAINT chk_children_gender CHECK (gender IN (1, 2)),
    CONSTRAINT chk_children_relationship CHECK (
        relationship IS NULL OR relationship BETWEEN 1 AND 11
    ),
    CONSTRAINT chk_children_status CHECK (is_active IN (0, 1)),
    CONSTRAINT chk_children_notes CHECK (notes IS NULL OR CHAR_LENGTH(notes) <= 2000)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

- Parent migration first (000012), Child second (000013); MySQL 8.0.16+ enforced CHECK, strict SQL mode, UTC, actual InnoDB, connection/database identity verified. One CREATE per migration, no DML/grants in migration. DDL implicit commits mean the two migrations are not one atomic transaction; fail safely, inspect and resume forward if second fails. No destructive down; follow F01 protected data-preserving rollback policy. No changes to historical migrations, no production migrations/backups executed.
- Child unique composite starts guardian_id and supports FK/lookup/EXISTS. No duplicate single guardian_id index. Primary keys for PK lookup/default order; unique ASCII phone including inactive. UNIQUE(photo_path) for one owner and efficient reference existence, multiple NULL valid; reference is generated key, not filesystem path/URL. Duplicate file key is an internal fault, not a name/phone business conflict.
- Initially no separate is_active/gender/name, guardians active/name or (guardian_id,id) indexes. Measure actual plans before deciding. Leading-wildcard search generally cannot use an ordinary B-tree seek for substring; do not assume every scan is unacceptable or that a status-only index helps. No full-text index/cache/search service.
- Candidate collation requires real Arabic/English comparisons (Ahmed/ahmed, أحمد/احمد, محمد/مُحَمَّد, علي/على, هبة/هبه, trimmed trailing whitespace, accent/Unicode variants). Report actual equality under both SELECT and UNIQUE and literal LIKE, no invented result or automatic Arabic folding. Compare with F01/Activities collation behavior where useful, not silently redefine name equality. If observed outcomes conflict with business expectations, stop affected implementation and ask for reviewed equality rule before changing DDL.
- Name nonblank DB CHECK is a last defense, not full Unicode application trim. Strict application date parsing and Egypt-today check are not nondeterministic CURRENT_DATE CHECKs. Verify actual DATE representability and zero/invalid date rejection in MySQL; proposed minimum 1000-01-01 (storage range, not age policy). UTC instants, calendar DATE never UTC-convert birth date.
- Child belongsTo Guardian via guardian_id, Guardian hasMany Child. Child casts gender/relationship/is_active enums and birth_date immutable_date; Guardian casts is_active GuardianStatus. Default ACTIVE explicitly via enum/model and DDL, relationship nullable. Ordinary fillable only name/gender/birth_date/relationship/notes for Child, name/phone/address for Guardian; set guardian_id, photo_path and statuses explicitly inside authorized Actions. No SoftDeletes or age persistence; existing Customer mobile remains unchanged.
- Guarded historical forward fixture starts exact 11-migration schema/18 definitions/two markers, populated old roles/users/permissions/pivots/activities/customers/sessions/throttles and synthetic avatar references/files. Compare all old table schemas/rows/identities (except legitimate migration ledger additions); prove exactly two empty new tables and two new migration records, repeat migration no-op, preserve earlier fixture evidence. Test a synthetic backup serialization/restore or verified round trip; actual production backup/recovery separately approved.

## 4. TP03 — Request admission, normalization and exact API

Routes owned by People under existing global /api/v1. The exact ten logical route definitions and nine permissions are in spec section 5. Browser origin admission, stateful Sanctum, current active staff/single active Role/session, CSRF for state-changing calls; RequireFamilyCapability checks exact context permission and canonical positive ASCII route ID up to PHP_INT_MAX, before any domain lookup. No implicit model binding before permission. GET detail/photo and DELETE reject extra query/body/file inputs; index uses only validated query criteria. Native method and effective method must match except exactly approved Child multipart update. Existing Identity method override remains unchanged.

| Request | Allowed fields (public camelCase) | Transport |
|---|---|---|
| IndexChildRequest | page, perPage, filter, sort | GET query only |
| StoreChildRequest | name, gender, birthDate?, relationship?, notes?, exactly one guardianId or guardian, photo? | JSON / multipart POST |
| UpdateChildRequest | name, gender, birthDate?, relationship?, notes?, photo?, removePhoto? | JSON PUT / multipart POST with _method=PUT |
| ChangeChildStatusRequest | isActive | JSON PUT |
| ChangeChildGuardianRequest | exactly one guardianId or guardian, relationship? | JSON PUT |
| UpdateGuardianRequest | name, phone, address? | JSON PUT |
| ChangeGuardianStatusRequest | isActive | JSON PUT |

Guardian object exactly name, phone, optional address; no null or simultaneous alternate selector, no implicit match. Public enum values are actual integers (ChildGender 1/2, GuardianRelationship 1–11, ChildStatus and GuardianStatus 0/1); JSON string/float/bool coercion rejected. `removePhoto` actual JSON boolean only. Phone string exactly 11 ASCII digits after trim, no numeric coercion. Name string required after trim 1–255 Unicode chars; address optional <=500; notes optional <=2000; UTF-8 validation, preserve internal text, optional blank text -> null. Date exact YYYY-MM-DD with real calendar date and <= Egypt today; absent/null clears. No invented DOB. Full PUT omission of optional ordinary fields clears, but omitted/null photo retains. Revalidate canonical fields on trusted Action entry without unrestricted request->all() mass assignment. DB lookup/unique and live state under transaction, not validation-only prechecks.

Native JSON decode to object (not list/scalar), safe syntax 400, invalid shape/types/unknown keys 422. Reject request query as write data source, unexpected body/file field, state/guardian/status injection, photoPath/base64/URL. For multipart use actual parsed POST fields, nested `guardian[name]`, `guardian[phone]`, `guardian[address]` and one file `photo`; no data JSON wrapper.

```text
POST /api/v1/children
Content-Type: multipart/form-data; boundary=...
name=أحمد محمد
gender=1
birthDate=2020-05-15
relationship=1
guardian[name]=محمد أحمد
guardian[phone]=01000001234
photo=<native uploaded file>

POST /api/v1/children/7
Content-Type: multipart/form-data; boundary=...
_method=PUT
name=أحمد محمد
gender=1
relationship=1
photo=<native uploaded file>
```

PHP 8.2 native PUT cannot parse multipart files like POST. Extend FirstPartyCors' exact path admission (currently users/{id} only for override) to children/{id} ONLY: real POST, parsed multipart body, exact scalar _method=PUT, effective PUT, exact canonical positive route path and validated ID, no header/query/file/JSON overrides. Strip transport _method after admission, never an ordinary field. Do not enable native multipart PUT parsing, POST alias route, status/guardian/delete override, or global bypass. All authentication/CSRF/capability checks still run for effective PUT. Extend bootstrap trim/empty-string exclusions to these new routes for owned normalization. Recognize upload errors including native UPLOAD_ERR_* even if framework omits them; reject unexpected files/arrays and collision of textual photo with uploaded file. Bound upload reads and request size; invalid/malformed photo 422, whole-request limit 413 when Laravel handles it, upstream host may reject before app (verify deployment configuration later).

For multipart only normalize canonical allowed digit tokens to integer, preserving leading zeros of phone; require valid positive guardianId within PHP range. For removePhoto accept textual 'true'/'1' and 'false'/'0'. Reject other tokens, arrays, ambiguous selector input. Proposed precise null/empty handling is in section 12. No custom raw multipart parser or blanket claim to detect duplicate parts/JSON member names lost by native parsing; only observable shape and value checks unless separate parser review.

## 5. TP04 — Mutations, authorization, transaction outcome and locks

FamilyMutation owns one outer transaction, same default primary connection, no nesting, exact allowlist of seven write capabilities. Match current CustomerMutation behavior for exception state, restoration and logging; preserve existing Identity implementation. Validate and normalize outside transaction, stage candidate image only after initial admission/authorization and validation; inside lock recheck original staff session/capability. No image decode or filesystem IO inside transaction. `DB::transaction(..., 1)`; capture original session innodb_lock_wait_timeout, set 5 seconds, restore after known outcome; disconnect if unsafe restore/changed PDO/uncertain outcome. Five seconds is an InnoDB row-lock timeout, not an end-to-end request SLA. No blind retry after uncertain commit.

Order: permanent manager mutex (existing manager Role row) -> CurrentStaffMutation::lockPrepared(request, capability, no domain callback), including actor/session check -> required existing Guardian rows by ascending ID -> required Child row -> DML. Use lockForUpdate on authoritative PK; do not lock all siblings. Future domain writers must respect the reviewed lock order/ownership. Global mutex serializes all current cooperating access-protected mutations and does not eliminate deadlocks with other connections. No role-name permission bypass.

| Action | Domain work inside transaction |
|---|---|
| CreateChildAction | Existing active Guardian locked by PK; or create new active Guardian via ResolveGuardian and named phone unique. Insert active Child with explicit FK and optional new photo reference. Duplicate/error rolls back both inserts; existing Guardian never mutated. |
| UpdateChildAction | Lock Child by PK. Replace ordinary fields, optional relationship correction, keep Guardian/status. Photo keep/replace/remove; capture old key under lock. No-op when no changes where appropriate. |
| DeleteChildAction | Lock Child by PK. Check actual protected dependencies when owning features exist; delete unused record, capture photo reference, retain Guardian. No invented placeholder tables. |
| ChangeChildStatusAction | Lock Child by PK; set only enum status if changed; independent Guardian state, same-state success. |
| ChangeChildGuardianAction | Obtain current guardian id under mutex/fresh authority from primary, lock existing current and destination Guardians in ascending ID, then lock Child and verify unchanged source. For new destination create it within same transaction using ResolveGuardian, following current Guardian locking. Recheck destination exists/active; update only guardian_id and relationship, preserve Child ID/status/other fields. Same active target accepted, relationship-only update or no-op; inactive rejected even same. Unique conflict rolls back; old Guardian retained. |
| UpdateGuardianAction | Lock Guardian by PK; replace name/phone/address only; duplicate phone conflict; same own phone accepted. No children writes or copied contact data. |
| ChangeGuardianStatusAction | Lock Guardian by PK; update only status if changed, no cascade; same-state success. |

Re-read association under locks and never proceed on stale source; rare inconsistent source despite manager mutex requires safe failure and verification, not unbounded retry (proposed exact 503 in section 12). Use the actual unique/FK constraints as final authority. Last committed authorized full ordinary update wins; no optimistic token/ETag or version column, acknowledge stale form overwrite risk. Status/membership/photo preserved according to independent commands; no future agreement, payment, debt, subscription or attendance changes. New link to inactive Guardian rejected; inactive current Guardian may remain during ordinary edit. Eligibility for new/renewed subscriptions requires both active at future owning boundary.

Track `family_outcome` only in committed/rolled_back/unknown states. Known rollback requires evidence (same PDO/no transaction left, no commit attempt/connection ambiguity), map business/SQL exceptions only after rollback; retire invalid staff binding after rollback. Acknowledged commit remains committed if cleanup/session-response/diagnostics subsequently fail. On unknown commit/connection loss preserve files, disconnect unsafe connection, return safe 503, no replay. 1205/1213 -> 503 for identified lock failure; not blanket mapping for all SQL. Do not introduce Idempotency-Key table for CRUD; business uniqueness and state equality are not full idempotency. Repeated DELETE after successful deletion may return 404; clients verify actual state before retry on ambiguous response.

## 6. TP05 — API queries and projections

Reuse Spatie Query Builder callback filtering with a new request containing only validated scalar criteria (as ActivitiesQuery/UsersQuery do); callbacks capture exact typed values to avoid package comma splitting/boolean coercion. Default page 1/perPage 15, clamp valid positive perPage to 100 before query, malformed/nonpositive/out-of-range integer ->422; no offset overflow. Count and in-range page read in a primary-backed READ ONLY REPEATABLE READ next-transaction snapshot, eager load Guardian using same connection/snapshot, resolve resources within snapshot; no row lock in normal reads. No global/session isolation setting changes. Out-of-range/empty page -> items [] with count only, lastPage >=1, currentPage requested and effective perPage. Always data.items/data.pagination{total,currentPage,perPage,lastPage}, empty GET message. No Laravel raw links/meta.

Projected list columns: children(id,guardian_id,name,gender,birth_date,is_active), guardian(id,name,phone,is_active). birth_date internal only for age. No notes, address, photo_path, hasPhoto or timestamps in list. Detail projected child columns plus relationship, notes, photo_path for boolean hasPhoto; Guardian adds address; no path returned. Use Eloquent eager loading, no Lazy Loading in Resources; detail target 2 domain reads and consistent snapshot (clarify in section 12). GET detail/photo returns 404 after authorization if target absent. Explicit Resource arrays, enum->value, hasPhoto real boolean, birthDate YYYY-MM-DD/null. Capture Egypt local calendar today once per response; age in completed years, null if unknown. No date/timezone guess for null DOB.

Allowed filters only: search, isActive, gender, guardianId. Exact filters map typed values to children.is_active/gender/guardian_id. Search max100 characters after trim, valid UTF-8, blank ignored; default includes inactive; literal partial child name OR Guardian name OR phone (only ASCII search term checked against ASCII phone), grouped inside other filters. Use bound pattern `'%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%'`, LIKE ? ESCAPE '!', correlated whereHas/EXISTS by guardians.id=children.guardian_id. Never inject raw field names, no false wildcard expansion, preserve commas. Test all combinations and compare actual MySQL collation. Allowed sorts id/-id/name/-name only, default id DESC; name ASC or DESC with id ASC tie-break; no multi-sort, includes, sparse fields, unsupported filters or body/file. No N+1.

Targets (domain SELECT statements, not internal SQL execution/transaction/auth counts): nonempty index 3 (count + page + eager Guardian), empty/past-end 1, detail 2, photo normal 1 (exceptional single re-read allowed), each data-backed provider 1, enum provider 0. Stable count independent of page size up to 100. Measure actual HTTP SQL separately using guarded safe instrumentation. 201 create, other JSON mutation 200 with data: [], Arabic messages from TP09; GET uses approved resources only.

## 7. TP06 — Private photo storage and lifecycle

Extract only shared neutral processing primitives to app/Services/Images (ImageFormat, ImageNormalizer, NormalizedImage). Preserve existing AvatarFormat/AvatarImageNormalizer/NormalizedAvatar public behavior and avatar error field; e.g. thin adapter catches neutral invalid input and converts to existing localized field error (photo for People). Exact extraction mechanics are proposed, must not leak Identity-specific permissions or silently weaken current Avatar tests. No new packages, use installed GD/fileinfo.
- JPEG/PNG/WebP static only, 1–2,097,152 bytes, dimensions each 1–2048 and area <=4,194,304, actual structure/extension/MIME/header/decode agreement; reject animated, malformed, spoofed/trailing/polyglot/oversized inputs using existing AvatarFormat safety behavior. Bounded read, GD resample <=512x512 preserving proportions and transparency, no upscaling, reencode strip EXIF/metadata; jpg/webp quality 85, PNG compression 6, output <=2 MiB and verify normalized bytes/dimensions/format. No user filenames persisted; no base64/public URLs. Retain old avatar regression behavior, including existing format validation.
- Add dedicated config disk `people-child-photos`: local root storage_path('app/private/people/children'), private visibility/directory_visibility, serve=false, throw=true, report=false. Keep public symlink pointing only to app/public. Validate resolved root not public, private directories 0700, file 0600, reject symlink/nonregular file and path traversal; verify parent/root isolation, no exposure via alternate config or Identity disk. Random immutable 32 lowercase hex key + canonical jpg/png/webp extension, never reuse old key or trust caller path. Persist key only in photo_path (ASCII binary unique), not full path. Exclusive fopen x+b, verify complete write/flush/read-back/size/bytes/close; only own candidate eligible for partial-write cleanup. No arbitrary overwrites. Stronger parent-path/symlink checks than baseline, if necessary, are narrow reviewed improvements, not broad filesystem rewrite.
- Create or replace: normalize/stage after initial auth/validation, before transaction. Fresh check and locks inside transaction. Commit acknowledged -> keep candidate, delete unreferenced old only after primary exists check on unique key. Confirmed rollback -> retain old, clean unreferenced own candidate. Unknown -> retain both. Same for removePhoto=true and Child delete (no new candidate). Capture old key under Child row lock, not stale pre-read. File/database cleanup outside transaction. Never delete a referenced key; invalid key/ref check failure/filesystem failure -> retain and sanitized warning. Exclusive generated keys and no key reuse are essential to check-then-unlink safety; no general online orphan sweep racing with staging. Failure after acknowledged commit does not reinterpret transaction or cause retry. If partial stage fails, only its own exclusively created unreferenced file may be cleaned.
- GET /children/{id}/photo requires child.show. Authorize before lookup/read, use primary projected id/photo_path; missing child/null photo ->404. Validate stored bytes, key/root and file type/permissions; if old file unavailable during concurrent replacement, re-read current authoritative reference once, then read new file; unchanged missing/corrupt referenced file -> safe 500, removed child/photo ->404; no infinite retries. If permissions/session may change during exceptional re-read, follow existing authorized request boundary, do not expose additional record. Return only normalized bytes with actual Content-Type, inline fixed filename photo.ext, Content-Length, Cache-Control private, no-store, X-Content-Type-Options nosniff, server Request ID. No signed/public URL or list thumbnails. Test unauthorized paths and GET/HEAD semantics under existing route behavior.
- Crash/power loss can leave orphan/staged files or loss not covered by a DB transaction; verified write/flush not full storage durability guarantee. Keep warning and manual reviewed maintenance, no cron/Job or age-only deletion. Before any future cleanup, quiesce writes/confirm no live staging, prove references on primary and consistent backup, get separate approval for destructive operation. Hosting-managed daily backup must cover DB + private Identity avatars + Child photos, protected and consistent/recoverable together; recovery test with synthetic files/references and document actual hosting verification before release. No access to real child data or production backup now.

## 8. TP07 — Permission catalogue and provisioning

People-owned FamilyPermissions::CATALOGUE exactly nine keys/aliases from spec section 6. Manager initial F02 all nine; Reception initial index/show/store/update child + guardian update (five). No new Guardian CRUD/Photo grant, no direct user grants, no role-name shortcut. Existing active Role/session checks and six essential Identity admin grants unchanged; aliases stored nonempty Arabic, never overwritten/authorized by display text. Aggregate definitions in Identity PermissionCatalogue, exact case-sensitive web keys and duplicate rejection; count 27. Keep current 18 definitions, IDs, grant subsets and custom roles unchanged.

Reuse existing `identity_feature_provisions` (no schema change). New marker `people.children_guardians.v1`, prerequisites prior `activities.catalogue.v1` and `people.customers.v1` markers. FamilyCatalogueGrants with IdentityMutex ownership and single transaction verifies canonical active permanent roles, exact current web catalogue 27 and valid aliases/role mappings, both prior markers; completed marker yields no-op, fresh with inconsistent marker fails closed. Grant only missing nine/five defaults via native Role givePermissionTo; never sync/replace old subsets or infer all grants by role name on upgrade. Verify actual post-grant sets equal old union reviewed new defaults; insert marker last same transaction. First-install Activity provisioning already grants full current catalogue to manager; tolerate existing correct nine F02 grants and give only missing; fresh-only seeder sequence Activity -> Customer -> Family, same DML transaction. Existing routine seed additive definitions only, no regrant even after explicit revocation, no reset of credentials or aliases. Existing installation must first have reviewed additive definitions available and schema prerequisites; explicit separate upgrade command, not automatically executed on deploy:

```bash
php artisan identity:provision-family-catalogue --confirm-reviewed-upgrade
```

Register command in IdentityServiceProvider console-only. Extend the existing BootstrapManagerAction completed-marker prerequisite to include Family completion alongside Activity and Customer; preserve its existing genuine fresh-install, all-current-keys and founding ID protections. This is a narrow necessary integration (verified existing bootstrap checks both prior markers), not a new business rule. Require confirmation flag, reviewed upgrade and quiesced staff traffic; operator errors safe; fresh and existing paths verified separately, marker once despite overlapping calls, no blind retry or automatic correction of inconsistent legacy data, preserve custom roles/direct-grant detection. Provisioning uses same outer transaction and finite lock timeout/outcome discipline as Customer; cache invalidation via existing PermissionRegistrar after completion/rollback, fresh authoritative staff checks, sanitized warnings and operational reconciliation if cache/commit outcome uncertain. No new Redis/cache infrastructure. Do not invoke CLI against actual installation in this feature. Use guarded synthetic tests.

## 9. TP08 — Select providers

Register five providers beside customers in PeopleServiceProvider. Core SelectProvider interface, SelectRegistry and SelectController unchanged; 11 registered keys total. GET /api/v1/selects?selects=... exactly 1–5 distinct case-sensitive registered keys, no extra query/body/files. Auth -> validate all -> authorize all -> resolve each once in requested order. Any denied valid key returns entire 403 before any option query; invalid 422. All eligible results no LIMIT/count/pagination/search/meta/caching. Local frontend filtering, refresh after relevant writes. Read primary. Data-backed providers use SensitiveQueryScope around one projected query.

| Key | Eligibility / projection | Exact OR permissions (people. prefix) |
|---|---|---|
| guardians | active Guardians incl unlinked; id/name/phone, numeric value, label name + " - " + phone; name ASC/id ASC | children.store OR children.change_guardian |
| childFilterGuardians | guardians WHERE EXISTS child with matching guardian_id; any status for both; same value/label/order, no duplicate or unlinked | children.index |
| genders | integer 1/2, Arabic labels from ChildGender | children.index OR children.store OR children.update OR children.show |
| guardianRelationships | integer 1–11 ordered, localized from GuardianRelationship | children.store OR children.update OR children.change_guardian OR children.show |
| peopleStatuses | integer 1/0, Arabic نشط/غير نشط; reuse matching status code semantics | children.index OR children.change_status OR guardians.change_status OR children.show |

The child.show expansion is the reviewed TP08 correction for detail-only custom roles, only static enum options, no data-backed Guardian options or writes. Labels translated in module-owned lang/ar/people.php; no new translation table. Query with WHERE EXISTS leverages leftmost guardian_id of composite unique. No automatic inactive option bypass; detail shows current inactive Guardian if authorized. No children provider until real Subscriptions use case and both eligibility flags reviewed. 2 domain reads for all five F02 keys together; 0 for enum-only. Assert six existing providers unchanged, complete uncapped projection and no extra reads even when forbidden key is last.

## 10. TP09 — Errors, localization and privacy

Reuse ApiResponse::success/error/text, BusinessException, ApiErrors, RequestId. 400 malformed JSON, 401 auth/session invalid, 403 capability denied, 404 authorized absent record/photo, 405 method unsupported, 409 business conflict, 413 total request size if app-handled, 419 CSRF, 422 invalid input/file/shape/override/query, 429 existing throttles where applicable, 500 unexpected/inconsistent storage/SQL, 503 identified DB unavailable/lock timeout/deadlock/unknown outcome. No generic 503 for every fault or Retry-After unless genuinely known safe timing. Infrastructure can reject request before Laravel; do not promise JSON for upstream errors. No top-level code, no raw SQL, PII, stack or requestId in JSON. Server-generated X-Request-ID correlates each attempt, not an idempotency key.

| Proven failure | Mapping |
|---|---|
| SQLSTATE 23000 / 1062, exact default connection, known guardians INSERT/UPDATE uq_guardians_phone | 409 GUARDIAN_PHONE_ALREADY_EXISTS |
| SQLSTATE 23000 / 1062, exact children INSERT/UPDATE uq_children_guardian_name | 409 CHILD_NAME_ALREADY_EXISTS |
| Known inactive destination Guardian under lock | 409 GUARDIAN_INACTIVE |
| Known actual protected child reference / exact FK 1451 on delete, when owning features add it | 409 CHILD_HAS_DEPENDENCIES |
| 1062 uq_children_photo_path or unknown key/table/operation, unexpected 1452/3819 | safe 500 |
| Native 1205/1213, proven relevant connection failure / uncertain outcome | safe 503 per TP04 |
| Unknown SQL/other exceptions | safe 500 |

FamilyConstraintErrors only translates recognized constraint after confirmed rollback, inspect exact driver/sqlstate/operation/table/key identity including expected qualified key variants, never expose exception message/bindings. Do not claim a downstream FK currently exists. Existing actual FK is children -> guardians (guardian deletion not an API). Unknown future dependency failures stay safe 500 until explicitly reviewed owner mapping. Future deletion protection obligation retained.

Messages in lang/ar/people.php using ApiResponse::text, not inline in Controllers or Actions:
```php
'children' => [
    'created' => 'تم تسجيل الطفل بنجاح.',
    'updated' => 'تم تعديل بيانات الطفل بنجاح.',
    'deleted' => 'تم حذف الطفل بنجاح.',
    'status_changed' => 'تم تغيير حالة الطفل بنجاح.',
    'guardian_changed' => 'تم تغيير ولي أمر الطفل بنجاح.',
    'name_duplicate' => 'اسم الطفل مسجل بالفعل لنفس ولي الأمر.',
    'has_dependencies' => 'لا يمكن حذف الطفل لوجود ارتباطات مسجلة.',
],
'guardians' => [
    'updated' => 'تم تعديل بيانات ولي الأمر بنجاح.',
    'status_changed' => 'تم تغيير حالة ولي الأمر بنجاح.',
    'phone_duplicate' => 'رقم تليفون ولي الأمر مسجل بالفعل.',
    'inactive' => 'ولي الأمر غير نشط.',
],
```
Keep existing customers keys, enum translations (exact labels spec), safe field-validation messages with public camelCase nested fields (guardian.phone etc.); never interpolate submitted values or unknown field names into sensitive logs/errors. ApiErrors already translates selected Spatie Invalid*Query to 422. Add only family_outcome safe allowlisted committed/rolled_back/unknown to reporting. Existing request-level protections extend ProtectSensitiveQueries path matching to api/v1/children, children/*, guardians, guardians/* before effective-method dispatch; both Guardian providers individually use SensitiveQueryScope. Preserve query-log/event dispatcher state in finally on success/fault/nested scope. No raw query logs, events with bindings, dumped model, child/Guardian names, addresses, phone, notes/health, DOB, files/keys/paths, raw body, tokens/session/CSRF or unsafe exception strings. Extend dontFlash for nested guardian and sensitive fields, owned normalization paths and sensitive parameters. Safe pre-stream errors JSON, no binary bytes on denied/invalid reads. Prefer private/no-store on sensitive F02 responses (proposed addition in section 12); binary mandatory. Routine 4xx/CRUD success no technical error log; unexpected 5xx once with request ID, exception class, status, optional allowlisted outcome; cleanup warning without key/path and no false rollback. No new audit subsystem. Safe test metrics only synthetic, no production SQL dumps.

## 11. TP10 — Testing, performance and CI gates

Use guarded existing IdentityDatabaseTestCase and AuthenticationRaceHarness with independent native PHP HTTP processes, cookies/CSRF and actual InnoDB connections; never reset any other environment. Verify APP_ENV=testing, GITHUB_ACTIONS=true, DB_URL empty, exact localhost 127.0.0.1:3306 / kids_area_test / kids_area_ci, actual server/current database/account and MySQL 8/InnoDB before destructive fixture operations. Guard test-only barrier/fault routes/headers and temporary file roots; no runtime test hooks reachable in production. Real DB/native GD/storage, not mocked-only integrity. No real children/staff data. Synthetic files outside web root, clean only owned fixture.

Proposed test classes (combine only if clear responsibilities and AC traceability remain):
| Class | Primary coverage |
|---|---|
| FamilySchemaTest | Exact two DDLs, FK/unique/check/default/casts, collation matrix, null photo uniqueness, direct SQL negative checks |
| FamilyForwardMigrationTest | Populated exact 11-migration/18-permission/two-marker forward baseline preservation, two empty tables, repeat no-op, fixture backup round trip |
| FamilyProvisioningTest | Fresh 27 definitions/3 markers, existing 18 ->27, 9/5 defaults, preserve aliases/custom roles/revocations, prerequisite/confirmation/rerun/rollback/overlap |
| ChildReadHttpTest | Index/detail contract, literal grouped search, exact filters, stable sort, clamp/invalid/out-of-range, computed Egypt age, snapshot concurrency |
| ChildWriteHttpTest | New/existing Guardian create atomic, full PUT, independent status, delete unused, reject duplicates and inactive links |
| GuardianWriteHttpTest | Shared contact update, independent status, reassociation existing/new/same target, retention and conflict |
| FamilyAuthorizationHttpTest | Native session/CSRF, independent capabilities incl custom roles, no role bypass, invalid method/target admission before PII reads |
| FamilySelectHttpTest | Five keys, provider authorization ORs incl show-only enum, both Guardian eligibility sets, complete options, batch all-or-nothing before reads, existing six |
| ChildPhotoHttpTest | Native multipart create/update override, JSON retain/null/remove, private binary GET, headers, content/size/shape errors, auth |
| ChildPhotoInfrastructureTest | Shared image normalizer boundary, metadata stripping, dimensions/transparency, exclusive file/collision/symlink safety, all outcome cleanup and read race |
| FamilyConstraintErrorsTest | Narrow known duplicate mapping, unrelated SQL fails safely; actual FK only and future owner obligation |
| FamilyRaceHttpTest | Native concurrent create/rename/reassign/phone collisions/deactivate/revoke/status/edit/delete/photo, both ordered outcomes |
| FamilyFaultHttpTest | Fail after Guardian insert/child DML, real native 1205/1213, lost commit acknowledgement after actual commit, postcommit session fault, storage/cleanup failures, no replay |
| FamilyPrivacyTest | Exact resources, sanitized logs/events/bindings/errors, no flash/private path, scope restoration, query absence on denial |
| FamilyPerformanceTest | Four synthetic scales, query count, EXPLAIN, memory/bytes/elapsed, lock/commit/throughput/image cost |

Preflight script (proposed tests/Support/family-catalogue-preflight.php) must run guarded real DDL and actual constraints/collation/literal-search cases before relying on migrations. Record safe structured FAMILY_PREFLIGHT_ENV/BASELINE/DDL/COLLATION/LITERAL_SEARCH/CONSTRAINTS/RESULT evidence, verify rollback/no residual synthetic fixture data, actual schema unchanged on non-destructive forward checks. No invented results. Reuse existing native harness extensions rather than a new parallel framework. Preserve historical Activity/Customer forward tests using exact historical definitions/fixtures; when whole-repo catalogue/route/select counts or fresh seed assertions are genuinely dynamic, update expected current totals with proof old subsets preserved; do not rewrite historical migrations or erase prior coverage.

Concurrency: both orderings when consequential: duplicate same child/Guardian phone, rename vs create/transfer, create or transfer vs Guardian deactivation, independent status vs reassignment, two full updates, edit/delete, same-target, shared guardian edit, permission revoke/session invalidation vs admitted waiting mutation, parallel photo replace/remove/read/delete, list count/page consistency. Expect one success and recognized409 for eligible duplicate scenario; assert final row/guardian/photo state and no orphan/new partial data. Force actual MySQL lock timeout and deadlock (not simulated exception only), prove one attempt, restore/disconnect and rollback or committed/unknown correctly. Lost commit ack fault must actually commit once then lose acknowledgement; prove no replay, safe response and retained files. Exercise storage failure before transaction, partial write, ref query failure, cleanup failure, unknown outcome, postcommit session/response fault. Prove unrelated CHECK/unique/FK errors not misclassified. Never create fake business dependency tables to claim subscription/history coverage.

Benchmark synthetic 200/500/2,000/10,000 children with varied guardians/siblings including active/inactive and unlinked, multilingual names, optional data and images. At least three measured samples per read/write case, median and maximum; more if variable. Compare list default/page/sort/search child/guardian/phone/combined filters, empty/past page, detail, both Guardian providers individually and batch, ordinary writes/create new Guardian/reassignment and concurrent contention, bounded image processing. Record environment (actual PHP/MySQL versions), cardinality/selectivity, rows returned/examined where measurable, domain and total HTTP SQL counts, elapsed timings, EXPLAIN plans, raw response bytes, PHP peak memory, lock waits, transaction/commit duration, concurrent throughput, image processing CPU or elapsed cost and normalized file size. Use only protected synthetic instrumentation; no raw bindings or production benchmarks. Targets: 3/1/2/1 for nonempty list/empty/detail/normal photo; one per data provider, zero per enum; no N+1, no oversized ordinary list, no speculative indexes. No absolute response-time target chosen before evidence; compare measured plans and report unacceptable growth for decision rather than hide caps or silently add infrastructure. Shared global mutex and unbounded-by-count selects are explicit V1 growth trade-offs.

Extend .github/workflows/ci.yml with fourth `family-preflight` job (existing Foundation, Activity and Customer jobs retained). PHP8.2, actual MySQL8, locked composer install/check-platform-reqs/validate/audit; check required test filters discover nonzero tests; run guarded preflight, forward/provisioning/native API/authorization/Select/photo/race/fault/privacy/performance suites. Full Foundation PHPUnit regression incl Identity Avatar/Users/Roles/Sessions authentication and existing Activities/Customers/Core tests, Pint --test, module/scope and route cache before/after. Expected 37 route entries (27+10, GET includes framework HEAD as before), 13 migrations (11+2), 27 catalogue definitions (18+9), 11 live providers (6+5). Verify exact registered scope, no added POST alias or photo write, dependencies unchanged. Don't claim these counts until actual execution. Require all four jobs and applicable steps green at exact reviewed implementation head; do not rely on stale docs-only CI or unrun tests. Record real job IDs, commands, counts, AC status and performance findings in tasks.md and single handoff. Obtain explicit feature merge approval, verify exact head/base and resulting merged tree/HEAD; no production operation.

| Acceptance group | Primary evidence |
|---|---|
| AC01–AC04 | registration, atomicity, input/native transport and failure fixtures |
| AC05–AC08 | unique/inactive/independent entities, exact DDL and MySQL comparisons |
| AC09–AC12 | Child full edit/shared Guardian update/transfer and rejection |
| AC13–AC16 | independent status, eligibility, safe unused delete/retention; future actual downstream FK/history checks owned by their features |
| AC17–AC20 | index/detail/select projections, filters/snapshot/query counts and all-or-nothing registry |
| AC21–AC24 | nine capabilities, one-time provisions, unauthorized/no-domain-read, photo CRUD/read/privacy |
| AC25–AC28 | native race/fault/unknown outcome/storage lifecycle, measurements and complete regression |

All 28 F02 ACs Not Run at this documentation checkpoint. AC16 evidence must distinguish actual F02 retention/restrictive FK design from future owning-module dependencies that do not exist yet; no claim of testing future subscriptions, attendance or financial history. Report any Not Run/Failed applicable check as blocker; future obligations not silently passed as runtime behavior.

## 12. Written-plan clarifications and remaining evidence gates

The accepted conversation decisions include same active target, photo:null retention, scoped multipart override, blank-search no filter, id ASC tie-break, child.show enum reads, UNIQUE(photo_path), new marker/CLI and fourth CI job. The following implementation details were included in the written plan review and accepted for task preparation; they remain subject to actual verification, and any evidence-driven behavior change requires separate review:
- Date: use strict representable YYYY-MM-DD from 1000-01-01 to Africa/Cairo today, date-only input and completed-year age; capture one Egypt date per request. Optional JSON date/relationship omitted/null accepted, invalid empty string rejected; multipart optional empty date/relationship normalizes to null. Define and test leap-day age consistently (propose completed calendar years with March 1 anniversary in non-leap years). No age-based restriction. Validate exact date semantics before implementation.
- Native parser: require exactly one present non-null Guardian selector; no ambiguous arrays. Canonical positive integer tokens in multipart/route, strict enum decimal tokens and booleans as above. JSON photo null permitted on create (no photo) and update (retain), scalar text photo in multipart rejected unless omitted; ordinary blank optional text normalizes null. Explicit removePhoto:null invalid. Native PHP may collapse repeated keys before app; do not promise detection of unobservable duplicates.
- Detail uses same short primary read-only snapshot as index for two SELECTs, not two inconsistent independent autocommit reads. Verify photo exceptional re-read once. Add private/no-store to sensitive JSON as well as mandatory binary privacy, preserving envelope and unrelated API behavior.
- If a competing external write changes source Guardian between initial primary read and locked Child recheck despite shared mutex, stop with safe 503 (confirmed retryable conflict/outcome, no automatic retry), no stale write. Do not add locks to all children or broad schema changes without evidence.
- Exact shared image primitive API/wrappers, path isolation and storage capability checks, safe normalization errors, class names/test grouping and migration timestamps finalize during tasks/implementation review within approved behavior. No weakening Avatar contract.
- Real MySQL comparison/constraint results, actual query plans, output/CPU/memory and concurrency evidence, actual host daily consistent backup/restore policy are not known yet. If any observed fact invalidates a decision, record blocker and seek review; don't silently change approved equality or security. Host verification/production backup remains separate protected operation.

Next: review the prepared [tasks.md](tasks.md); documentation-only PR #20 merge requires separate explicit approval; implementation branch from verified develop afterward and after separate implementation authorization. No runtime code, migration execution, grants, new dependency, production access, or feature merge authorized.
