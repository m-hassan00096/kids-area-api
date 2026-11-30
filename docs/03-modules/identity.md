# Identity Module — Module Reference

> **Status:** F01/F02/F03 merged (PR #6/#8/#10); F04 Roles merged via [PR #12](https://github.com/m-hassan00096/kids-area-api/pull/12) at fd77cd022ab79248ad59cd99cc8a43a780e29504. Final exact head f455b6c481e4c0c7036b0c8b51d137717c1b24c4, CI 45842208192: 206 tests / 16656 assertions, Pint 184; 44/44 tasks, 12/12 acceptance criteria verified in isolated CI, merge tree identical. Execution evidence in [Roles tasks](../../specs/identity/roles-management/tasks.md) and live PR #12. F05 Audit remains deferred; no production migration/deployment.
> **Path:** `docs/03-modules/identity.md`
> **Scope:** One Kids Area location; Laravel 12 API-first modular monolith, MySQL 8 / InnoDB.
> **Owning module:** `Modules/Identity`.
> **Related standards:** [Backend Architecture](../01-architecture/backend-architecture.md), [API Standards](../02-standards/api-standards.md), [Permissions Standards](../02-standards/permissions-standards.md), [Database Standards](../02-standards/database-standards.md), [Error Handling Standards](../02-standards/error-handling-standards.md), [Localization Standards](../02-standards/localization-standards.md), and [AI Workflow Rules](../02-standards/ai-workflow-rules.md).

## 1. Purpose and boundaries

Identity owns staff accounts, authentication, profile password changes, role and permission administration, initial-access provisioning, and access-change audit evidence. The system is an **internal staff application**. Each staff operator has an individual account. Children and guardians do not log in in V1.

The authenticated staff model is `Modules/Identity/app/Models/User.php`, configured as the canonical Laravel auth User with Spatie `HasRoles`. Do not introduce a parallel `App\Models\User` identity source. An HR `Employee` is a distinct entity owned by Employees; employment status, job title, contract or attendance does **not** automatically confer application access.

Identity owns authorization infrastructure, but **each business module owns its permission definitions and its own record/state authorization rules**. Identity does not directly edit attendance, subscriptions, payroll, payments or cashier records.

V1 exclusions: multi-tenant/branch access scopes, shared operator logins, guardian/child authentication, multiple roles per User, direct User permission grants, automatic super-user authorization, impersonation, password-reset emails/SMS, publicly exposed recovery endpoints, Redis, queues, cron/scheduled authentication workers and additional custom RBAC engines.

## 2. Actors and access model

| Actor | Agreed access model |
|---|---|
| `manager` | One of two seeded technical roles. More than **one User may have this role**. The initial mapping explicitly grants all approved at-install permissions; no automatic super-user bypass. |
| `reception` | Seeded technical role with approved routine reception/attendance/cashier permissions only. |
| Custom-role operator | One active, configurable role, with an explicitly assigned subset or full set of the fixed permission catalogue. |
| First User (`users.id = 1`) | Protected founding administrative account; rules are tied to its immutable numeric ID, **not to the current role name**. |
| Technical deployer | May run the one-time initial provisioning command and perform an explicitly controlled manual recovery outside the normal application UI. |

A staff User holds **at most one persisted role**; any authenticated protected operation requires **exactly one assigned active role** and an active User account. **Approved Single Role implementation (2026-11-25):** after inspecting the actual installed Spatie schema (Teams disabled), add a compatible MySQL unique index **equivalent to `UNIQUE (model_type, model_id)`** on `model_has_roles`, so a User can never retain two Role assignment rows. Replace roles only through authorized `syncRoles([$role])` inside an InnoDB transaction with a lock/consistent serialization on the affected User; never insert pivots manually. Check current active User/Role and exactly one membership on every protected access, failing closed for zero, multiple, inactive, or unexpected direct User permission grants. The unique index enforces **at most one**; middleware enforces **exactly one active**. Spatie permissions use **one `web` guard**, and Users never receive individual direct permissions. Test concurrent reassignment against a real MySQL 8 database; any required installed-version compatibility adjustments belong in the reviewed `plan.md`, not an assumed vendor schema.

An effective technical permission authorizes an attempted action. Required record-state checks, valid target conditions, business constraints, and the last viable administrator invariant still apply. Do not use `Gate::before()` or a wildcard Manager bypass.

## 3. Authentication — approved business behavior

### 3.1 Login and passwords

- Login identifier is a **unique, case-sensitive `username` plus password**, not email or phone. `Mohamed.Admin` and `mohamed.admin` are **different identifiers and may belong to different Users**. Email and phone are nullable but must be unique when provided.
- Password minimum is **8 characters**. Mixed-case letters, special symbols and digits are **not mandatory**. A password such as `mans123456` is syntactically valid. Hash passwords with Laravel's supported secure password hashing; never store or return plaintext.
- No public Forgot Password, self-service email/SMS recovery or password-reset API.
- **Profile:** every authenticated User may change their **own** password by entering `currentPassword`, `password` and `passwordConfirmation`. The current password is never revealed.
- **Users editing:** `PUT /api/v1/users/{user}` may include a new password and confirmation for **another** User under `identity.users.update`; the target's current password is not required. Missing or empty password means **do not change** it.
- A User cannot bypass the current-password check for their **own** password through the Users update route; the self-service flow is the Profile endpoint. This also applies to User ID 1.
- **Approved 2026-11-25:** Successful password changes invalidate **all** authenticated sessions of the affected User, including the initiating current session for a self-service Profile password change. The User must log in again with the new password. Future administrative reset in Users Management applies the same all-session invalidation to the target User, without logging out an unaffected actor. The Auth plan must define race-safe invalidation.
- Passwords, password hashes, session cookies, credentials and raw password-bearing request bodies are excluded from responses, audit and application logs.

### 3.2 Login protection and account states

- **Approved 2026-11-25:** Five failed login attempts for the same exact case-sensitive username within one minute trigger a one-minute temporary throttle (`429`). Additionally, thirty failed login attempts from the same client IP within one minute across usernames trigger a one-minute temporary IP throttle (`429`). Both limits apply; no permanent account lockout solely from failed attempts. Do not expose account existence. The Authentication spec/plan define counting boundaries, trusted client IP resolution and concurrency-safe enforcement.
- Use the same safe Arabic error for unknown username and incorrect password; no account enumeration.
- Disabled Users, Users without exactly one role, and Users whose assigned role is disabled cannot log in.
- Every **protected subsequent request** rechecks fresh User and role activation and effective authorization; disabling a User or role takes effect on newly authorized requests after commit.
- Normal unauthorized HTTP behavior: unauthenticated `401`; authenticated but inactive/role-invalid/forbidden `403`. Use the shared JSON error envelope.

### 3.3 Sanctum Cookie / Session authentication

**Approved transport:** Laravel Sanctum **stateful browser Cookie/Session** authentication rather than browser Bearer-token authentication.

- Protected business APIs use `auth:sanctum` with the approved `web` guard and separate staff-active/role and permission checks.
- Frontend obtains CSRF protection via Laravel/Sanctum's `GET /sanctum/csrf-cookie` as part of the login flow; write requests use appropriate CSRF and credentialed browser requests.
- Login regenerates the session identifier; Logout invalidates the **current** session and its CSRF state.
- Session expiry is **12 hours (720 minutes) of inactivity**. An authenticated server-observed request refreshes activity; an idle open browser tab does not itself keep a session valid.
- Password changes invalidate all authenticated sessions of the affected User, including the current session. No retained-current-session exception; require a new login. Prevent stale sessions from being resurrected by overlapping requests.
- **Approved 2026-11-25:** Use database-backed sessions on MySQL 8, viable on cPanel, without Redis, queues, workers or cron. Exact session table, indexes, cleanup and cross-session revocation mechanism belong to the Auth plan.
- Enforce HTTPS, secure cookie flags, correct SameSite/domain scope, explicitly allowed stateful frontend origins, credentials-aware CORS, CSRF failure mapping (including `419` where applicable), and no HTML redirect for Laravel-handled API errors.
- **Domain names and exact Cookie/CORS settings remain deployment-specific**, to be configured when the frontend origin is known. They do not reopen the approved Cookie/Session transport decision.
- **Approved 2026-11-25:** The authenticated `me` Resource omits the top-level User `id`. This is a public payload choice only, not a schema change. Keep the canonical internal User ID and founding ID-1 protection unchanged. The approved [Authentication spec](../../specs/identity/authentication/spec.md) defines the remaining Resource fields, including nested Role id, stored User name/username, Role name and actual permission keys (Feature 04 removes nested Role aliasName); no top-level User id.

### 3.4 Initial Manager bootstrap and loss of access

- Idempotent seeders create the fixed technical role/permission catalogue and starting `manager` and `reception` roles with approved initial explicit grants.
- A **separate, secure, one-time Artisan command** provisions the first active Manager User; do not hardcode or print any default password in a seeder or source file.
- **Approved prerequisites rule (option A, 2026-11-25):** Bootstrap must **only read and validate** the required existing seeded RBAC prerequisites before creating the founding User: both seeded active Roles, the ten approved Identity Permission definitions under the `web` guard and the complete first-install `manager` grant set. If required Role/Permission rows or Manager grants are missing/inconsistent, **stop with an actionable operator message to run the approved additive seeders first or use a separately reviewed correction process**. Bootstrap must **never invoke a seeder or silently create/repair/grant Role/Permission records**. Failure must leave all data unchanged. Routine seeders remain a separate, explicit operator step.
- **Approved bootstrap precondition:** the entire `users` table **must be empty**. If **any User row exists**, regardless of its ID, role or active state, the command must **reject the run without changing data**. It must never overwrite, reuse or reset an existing User, nor create a second founding account. Re-running bootstrap after the first successful provisioning fails safely; this differs from the intentionally repeatable permission/role seeders.
- Because special protection uses **`users.id = 1`**, bootstrap must verify that the founding account will in fact have ID 1, or **fail safely**. An empty table alone does not guarantee the auto-increment next ID is 1 (e.g. previously removed rows). The implementation must not silently reset an existing table's auto-increment state or write a different founding ID; the precise safe check/creation and concurrent-run serialization belong in the approved plan.
- Normal reseeding never resets passwords, activation, role names, permission aliases or live customized grants.
- If the last usable administrative credentials are lost, the system has **no separate automated emergency-recovery command or hidden API**. Operators contact the technical owner for a **controlled manual server-side recovery**, with safe password hashing and appropriate documented audit evidence. This does not create a new user-facing feature.

## 4. Staff User management

### 4.1 Account fields and username

Proposed account core, subject to migration-level type/length verification: `id`, `name`, `username`, optional `email`, optional `phone`, hashed `password`, `is_active`, `created_at` and `updated_at`. Role assignment is a Spatie relation, **not `users.role_id`**. JSON uses `camelCase`; database columns use `snake_case`.

- `username` is required and stored **exactly as entered with respect to letter case** (e.g. `Mohamed.Admin` stays `Mohamed.Admin`, not `mohamed.admin`). Allowed characters are ASCII Latin letters **`A-Z` and `a-z`**, digits `0-9`, `.`, `_` and `-`; length **3–50**.
- **Approved case-sensitive uniqueness and Login:** `Mohamed.Admin` and `mohamed.admin` are **different valid Usernames**, and two distinct accounts may hold them. Matching during Login must honor the exact letter case entered; do not automatically lowercase or use a case-insensitive username lookup. Uniqueness applies across **all retained Users, including inactive accounts**, with a MySQL 8 **database-enforced case-sensitive unique constraint** using a verified suitable collation/index strategy. Do not rely on an application-only pre-insert query.
- Authorized Users update may change a username if the unique constraint remains valid; record relevant historical change metadata.
- All newly created staff Users are **active immediately** (and receive one active role and an initial password).
- `email` and `phone` are **nullable and independently UNIQUE when provided**: multiple Users may have `NULL` email/phone values, but two retained Users (including inactive accounts) may not have the same non-NULL email or phone. These are contact fields, **not login identifiers**. Enforce each uniqueness rule in MySQL 8 as well as request validation, including concurrency checks.
- **Approved email behavior (2026-11-25):** Preserve the email casing as entered for storage/display, but make **email uniqueness case-insensitive** across all retained Users, including inactive accounts. For example, `Ahmed@Gmail.com` and `ahmed@gmail.com` are considered one email and cannot belong to two Users. Enforce this with an appropriate MySQL 8 unique comparison/index, not just Laravel validation. **This does not change the distinct, case-sensitive Username rule.**
- **Approved phone validation (2026-11-25):** V1 accepts an **optional Egyptian-format local phone number consisting of exactly 11 ASCII digits (`0`–`9`)**. Check **only digit characters and exact length 11**: no additional prefix rule (such as starting with `01`), operator lookup, or other mobile-number validity check is required. Keep the value as a **string** to preserve leading zeros; do **not** convert to `+20` / E.164 or accept alternative international/spaced/hyphenated notation in this field in V1. Every non-NULL phone value must remain **unique** across retained Users, including inactive ones. Because only digit strings of fixed length are accepted, direct stored-value equality defines phone duplicates. Empty optional input must not be stored as an arbitrary duplicate non-NULL empty string; exact request handling of empty string versus `NULL` is specified in Feature 01 validation.
- **Approved Feature 03 correction (2026-11-25):** Users table displays avatar, name, username, phone, active state and role; response includes `userId`, omits `createdAt`. Search name, username or phone; filter active state and role with the approved Laravel/Spatie Query Builder; pagination default 15, maximum 100. Staff avatar accepts PNG/JPG/WebP, max 2 MB. Private storage per API standard; exact upload/read/Resource details approved in Feature 03 spec; technical plan approved; preliminary feasibility passed, implementation evidence pending.
- User select and role input cannot bypass server-side authorization; inactive roles are not eligible for new assignments.

### 4.2 Operations and permissions

**Version boundary:** The original Users CRUD table below describes the verified pre-Employees baseline. The user-approved Employees F01 target supersedes standalone Users administration only at its reviewed implementation/cutover; see §4.5 and [Employees Core spec](../../specs/employees/employees-core/spec.md). Do not treat this historical baseline table as an instruction to retain ordinary Users CRUD after cutover.

| Method | `/api/v1` path | Permission | Behavior |
|---|---|---|---|
| GET | `/users` | `identity.users.view` | Authorized index, search, filters, pagination |
| GET | `/users/{user}` | `identity.users.view` | Authorized detail |
| POST | `/users` | `identity.users.create` | Create active User, one active role and initial password |
| PUT | `/users/{user}` | `identity.users.update` | Update basic fields, optional password, role, activation state |
| DELETE | `/users/{user}` | `identity.users.delete` | Delete only if protected historical dependencies and special rules permit |

**`identity.users.update` intentionally covers password reset for another account, role replacement, and activation/deactivation**; there are no separate update-role, change-status or administrative password-reset capabilities/endpoints. Only `identity.users.delete` is distinct from update.

The `PUT` is a full update of the documented mutable non-password fields; `password` is a deliberate optional exception. If omitted or empty it preserves the existing hash. Nonempty new passwords require confirmation and validation. Every sensitive change rechecks the current state and required invariants in its Action.

An actor with `identity.users.update` may update another Manager's account just like another User, **except User ID 1**, and is not blocked merely because the target has a high-privilege role. This permission must therefore be understood as security-sensitive when granting it. Direct self password reset through Users is disallowed; self password change uses Profile.

### 4.3 Protected founding User (`id = 1`)

**This rule is based on immutable numeric User ID, not the Manager role or username.**

1. **No actor may ever hard-delete User ID 1**, including its owner.
2. **No actor may deactivate User ID 1**, including its owner. The record must stay active.
3. **No different User may update User ID 1**, even if that actor holds `identity.users.update`, all explicit permissions, or `manager`. An unauthorized update returns `403`.
4. User ID 1 may edit their own ordinary data and, if possessing the required permission, role assignment, **subject to last-viable-administrator protection**. Unchanged `roleId` and `isActive=true` in a full PUT do not constitute forbidden changes.
5. User ID 1 can change their own password **only from Profile with their current password**, not from the Users reset flow.
6. API, Action and authorization tests protect this rule even when the frontend would hide or disable a control.

### 4.4 Conditional hard deletion

**Historical baseline:** The conditional deletion rules in this subsection describe the original Identity feature. Employees F01 retires the standalone User delete route; linked accounts may be disabled but not deleted/unlinked in V1 Employees Core. The protected founding account and all historical deletion/evidence safeguards remain applicable to any separately approved future deletion feature.

Hard delete is explicitly allowed for a User **only when no important operational/historical dependencies exist**. Examples that **block** deletion include posted receipts/payments, cashier shifts, important attendance/action history, sensitive administrative evidence or other relationships identified by their owning modules. For a blocked deletion, return `409 Conflict` with a safe Arabic message recommending account deactivation.

- The founding User (ID 1) can never be deleted. An authorized deletion of another Manager still cannot remove the **last viable administrative path**.
- Deleted User credentials and live session state are invalidated. No delete cascade may remove protected payment, attendance, shift, invoice, activity or audit evidence.
- A mandatory identity audit record **by itself** (such as the creation event) must not permanently prevent deletion of a User who performed no important operation. Preserve the event with durable historical actor/target identification, using a reviewed FK/snapshot scheme in the feature plan.
- Retain the relevant history and technical identifiers after deletion, without retaining unnecessary secrets. Every cross-module data owner defines which FK/reference protects its important records.
- Check dependencies, special protections and transaction-safe locking **at deletion time**. Do not rely on a pre-delete UI check or permit a concurrent referenced operation to disappear.

Deactivation remains the alternative for any otherwise nondeletable account. **Approved Feature 03 (2026-11-25):** disabling a User invalidates all their sessions; re-enabling never restores them. An eligible active-role change keeps sessions and applies fresh grants on the next protected request. Self-deletion is forbidden for all Users. An existing inactive role can be retained on ordinary edits, but cannot be newly assigned or used to re-enable a disabled account. Deactivation retains the role/history and does not automatically reassign the User.

### 4.5 Approved Employees F01 account administration target (2026-11-29)

See [Employees reference](employees.md) and [Employees Core spec](../../specs/employees/employees-core/spec.md). The user approved independent General Information / Login Account tabs within Employee management, no standalone ordinary Users screen, no existing-user picker, and no duplicate personal phone/photo. Identity continues to own User credentials/roles/sessions. This is a target contract awaiting reviewed plan, tasks and implementation, not current runtime evidence.

| Existing route | F01 target |
|---|---|
| GET /users | Retire |
| POST /users | Retire |
| DELETE /users/{user} | Retire |
| GET /users/{user} | Founder actor ID 1 and target ID 1 only, existing users.view |
| PUT /users/{user} | Founder actor ID 1 and target ID 1 only, existing users.update and all existing founder protections |
| GET /users/{user}/avatar | Founder actor ID 1 and target ID 1 only, existing private avatar contract and users.view |

Retain existing `identity.users.*` technical definitions; `identity.users.delete` has no live deletion operation after cutover. Account read in employee detail requires employees.employees.show AND identity.users.view; employee-scoped account POST/PUT require employees.employees.show AND existing identity.users.create/update respectively. Create active account only for an active employee with no account, atomic link. General employee edit synchronizes the linked User name through Identity-owned constrained operation; no other credential/account field changes via general edit except authorized atomic deactivation. No new linked User phone/avatar copies. Employee active-to-inactive plus linked active User deactivation requires both employee-update and user-update authority, revokes all target sessions and preserves last viable admin in same transaction. Re-enable employee does not re-enable login; no active login for inactive employee. No founder link, self password-reset bypass, automatic deletion or standalone account creation. Preserve auth/me, login/logout, Profile password, role CRUD, stored roles and existing roles/userFilterRoles/permissions providers. New linked users continue to have one active eligible role at creation, existing disabled-role retention rules on ordinary updates, and exact username/password/email constraints.

Existing non-founder accounts without Employee links, if any, require explicit separately reviewed upgrade resolution before cutover (no automatic mapping/deletion/disabling or production operations). Fresh install bootstrap founder remains standalone. Plan must inventory affected routes/validation, native session invalidation, transaction ownership, tests and upgrade order; block unsafe cutover. Nine-essential target below, not a new role bypass.

## 5. Roles and permission catalogue

**Approved naming correction (2026-11-26, Feature 04):** Role `name` is the single stored and displayed role name; remove `roles.alias_name` through a reviewed forward migration. Permission `name` stays a stable technical key and `permissions.alias_name` stays the stored display label. Permanent `manager` and `reception` names, IDs, active-state/deletion protections and mutex identity remain unchanged; authorized custom roles use unique Arabic/English names and can be renamed without changing their ID, assignments or permissions. Role resources omit `aliasName`; role Select labels use `roles.name`. The historical F01–F03 checkpoints describe the pre-change schema; F04 implementation on PR #12 has verified the approved name-only schema and Resource/Select compatibility on isolated CI. Develop remains unchanged until explicit merge.

### 5.1 Role lifecycle

The seeded technical roles are **`manager` and `reception`**. Both are permanently present, **must remain active**, and **cannot be disabled or deleted**, even if unassigned. Their names cannot be renamed. Their explicit role grants may be edited subject to authorization and the last viable administrative path invariant.

Custom roles may be created, assigned to Users, edited, activated/deactivated and **hard-deleted if and only if they have zero assigned Users**, including inactive accounts. Role deletion removes its permission pivots, **not the shared Permission catalogue or historical audit**. Reject deletion of a used custom role with `409`. No auto-reassignment occurs when a custom role is deactivated.

Role `name` is the stored display name, unique within `web`; a custom role may be renamed by an authorized update, but the permanent role names are immutable. `guard_name` remains stable. There is no role alias column in the Feature 04 target schema. `roles.is_active` determines eligibility for new role assignments and protected access. A custom role can be disabled while assigned. **Approved F04 D08:** on active-to-inactive transition advance the credential generation once for every assigned User (including inactive Users) and invalidate all their authoritative sessions atomically with the Role update. Keep User active flags and assignments; reactivation never restores old sessions. Rename/grant-only changes do not revoke sessions.

### 5.2 Role CRUD and technical capabilities

| Method | `/api/v1` path | Required capability |
|---|---|---|
| GET | `/roles` | `identity.roles.index` |
| GET | `/roles/{role}` | `identity.roles.show` |
| POST | `/roles` | `identity.roles.store` |
| PUT | `/roles/{role}` | `identity.roles.update` |
| DELETE | `/roles/{role}` | `identity.roles.delete` |

The `PUT` edits the custom role's unique name, activation for custom roles, and the role's selected Permission identifiers; protected role names stay unchanged. All five role operations are **independently permissioned**. `identity.roles.update` allows the actor to grant/revoke **any predefined approved web catalogue Permission** to a Role, **even when the actor does not personally hold that permission**, subject to the protected baseline roles and last viable administrator rule. **Approved 2026-11-26 (F04 D01):** `identity.roles.store` may likewise grant any existing approved web catalogue Permission when creating a custom role; it does not implicitly assign that role or its permissions to the creator. There is no separate `identity.roles.manage` shortcut and no unrestricted Manager bypass.

These are intentionally powerful administrative permissions. Grant them explicitly, apply all security invariants, and record the required audit **after the deferred Audit feature is implemented**; no synthetic authority is derived just from the role's name. Before then, sensitive changes lack the central audit trail and must not be described as fully audited.

### 5.3 Permission definition, ownership and seeding

- Fixed technical permission names use stable lowercase English dot notation and the `web` guard; each owning module declares its approved definitions and initial Arabic aliases.
- Identity aggregates and **idempotently seeds** the catalogue, initial Role records and the **explicitly approved first-install** role-to-permission mapping.
- Initial `manager` receives **all approved permissions at first installation**, explicitly, not through a wildcard or unconditional Laravel Gate.
- Initial `reception` receives the separately approved **routine operating capabilities**, not sensitive administration by default.
- On later deploy/reseed, **add missing definitions only**; do not reset role names, permission aliases, active flags, custom role grants, passwords or any existing role's permissions; new catalogue entries are **not automatically granted to existing manager/reception roles**.
- The UI may assign/revoke existing Permission records **through authorized role creation/editing only**. It cannot create, rename or delete arbitrary technical Permission keys, and direct User grants are unsupported.
- `permissions.alias_name` is persisted permission display text; roles display their own `name` directly. Do not use display text as authority or introduce translation tables.
- Permission-cache coherence, post-commit revocation visibility and consistent Laravel/Spatie guard configuration are required and verified in the RBAC plan.

### 5.4 Initial reception scope

Reception is operational rather than administrative. The initial permission set, to be enumerated **by the relevant module feature specs** before seeding, covers:

- Register/view the required child/guardian data for reception workflows.
- Record required child/staff/trainer attendance, within owning module rules.
- Open and operate hourly sessions and their Start/Pause/Resume/Finish timers.
- Café/POS sales, invoicing, allowed collections, and the operator's own cashier shift.
- Create, renew and view monthly activity/nursery subscriptions; record installments/collections; **edit operational registration or group/schedule data** when capacity, attendance, delivered-session and payment integrity rules permit.

Reception does **not** automatically get refunds, sensitive pricing/financial corrections, HR contracts, payroll, unrestricted financial reports, Identity user/role administration or Identity audit access. The approved list is **not a substitute for real module-owned technical keys**; no speculative permission names or final mapping are invented here.

## 6. Last viable administrative path

**Multiple Managers are permitted.** Do not enforce a one-Manager-only constraint.

Every committed User/Role/permission mutation and any Employee mutation affecting account viability must leave **at least one active, usable User with exactly one active Role and all applicable effective essential access-management capabilities**. The verified pre-Employees baseline uses six: `identity.users.view`, `identity.users.create`, `identity.users.update`, `identity.roles.index`, `identity.roles.show` and `identity.roles.update`. **Approved Employees F01 target:** preserve these six and add `employees.employees.index`, `employees.employees.show`, `employees.employees.store` (nine total at cutover). Until reviewed atomic provisioning/activation and viability verification succeed, the existing six remain the implemented baseline; refuse unsafe upgrade, do not silently regrant unrelated revoked permissions. See [Permissions Standards §8.1](../02-standards/permissions-standards.md#81-protect-the-last-viable-administrative-path) and Employees F01. **The Role name is irrelevant**: an eligible active custom-Role User counts just as an eligible `manager` User does. No additional `identity.users.delete`, `identity.roles.delete` or `identity.audit.view` permission is necessary to satisfy this viability invariant. Protect the last viable path even if User ID 1 remains physically present: a present but unauthorized or otherwise unusable founding account is **not** proof of viable administration.

Apply one consistent MySQL InnoDB serialization/locking strategy across mutations affecting this invariant, re-evaluate inside the transaction and persist the authorized change atomically. **Do not introduce a separate `identity_access_guard` (or other sentinel) table**: the user explicitly rejected it as unnecessary; reuse a stable existing Identity record for necessary shared serialization (for example, the permanent seeded `manager` Role row), without treating the `manager` Role as the only viable administrator. The final row-lock ordering/isolation details belong in the Feature 01 plan and real MySQL 8 concurrency tests. **After the deferred Audit feature is implemented**, its mandatory change event must be written within that transaction. Return `409 Conflict` when an authorized attempted change would strand administration. Test genuine races between managers, assignments, role status changes, grant revocations and deletions. No hidden admin bypass.

## 7. Identity Audit and security logging — deferred implementation

**Scope scheduling decision (2026-11-25):** The user explicitly **postponed Audit Logs out of Feature 01**. No `audit_logs` table, Audit writer, actor/target snapshot history schema, audit API, or Audit persistence/failure tests are part of Identity Core & RBAC Foundation. **Option A — one shared, append-only audit log for the entire system — remains the preferred approved future design direction**, with module-scoped read permissions. The exact later implementation and release timing must be reviewed before exposing sensitive management changes in a real environment.

**Security limitation until Audit is implemented:** User/Role/permission/bootstrap mutations performed before the Audit capability exists **will not have a reliable central change-audit trail**, and later installation cannot reconstruct their exact historical before/after evidence. Do not claim they were audited or silently reconstruct events. Current authentication checks, account protections, transaction/locking invariants and normal application/error security controls remain mandatory. Reassess this known gap before production administration is enabled.

When the separate Audit feature is implemented, Identity must synchronously record **actual successful sensitive changes** with actor/system identity, target identity, action type, UTC instant, request ID when available, and minimal safe before/after fields:

- User creation, meaningful metadata edits, password changed (event only; **never the password/hash**), role assignment, activation/deactivation and permitted hard deletion.
- Role creation, name/activation changes, permission grants/revocations and deletion.
- First Manager bootstrap and approved privileged setup/grant changes.

**Once implemented**, required audit writes are **atomic** with their sensitive Identity mutation; failure of the audit write rolls the mutation back. Audit records are append-only to ordinary application roles and remain interpretable after a permitted User/Role deletion. Access to audit listing/details requires `identity.audit.view`. Until then, this capability is a reserved technical permission with **no active Audit read API**. There are no interactive audit create/edit/delete APIs.

Successful routine Login and Logout events **do not populate the administrative change audit**. Select suspicious authentication attempts and throttling patterns for privacy-safe **Security Logs** under Error Handling Standards, rather than creating fake access-change audit records.

Proposed read API (final filter/Resource definitions in the Audit feature spec):

| Method | `/api/v1` path | Permission |
|---|---|---|
| GET | `/identity/audit-logs` | `identity.audit.view` |
| GET | `/identity/audit-logs/{auditLog}` | `identity.audit.view` |

Authorized filters may include actor, target, event type and date range. Never return credentials, hashes, raw requests, session IDs or unrelated private staff/payroll fields.

## 8. Select Registry and authorization

Use the **approved central** `GET /api/v1/selects?selects=...` contract, not an Identity-specific dropdown endpoint or a different envelope. Feature 03 first implements the registry and only `roles` (Users create OR update; active assignment options) and `userFilterRoles` (Users view; active/inactive filter options). Feature 04 adds the `permissions` provider (verified on PR #12), independently authorized by roles.store OR roles.update, and historically used a maximum of three requested keys with the per-provider 200-option cap. The approved Select Registry Simplification (API Standards §8) supersedes those bounds after implementation/merge: up to five distinct keys and all eligible options without an option cap or pagination. Existing provider permissions and eligibility below remain unchanged:

- The requested `roles` options for **assignment** contain only active eligible roles; the administrator's full role list can show inactive roles.
- Role option `value` is the role ID and `label` comes directly from stored `roles.name` after Feature 04; no role alias or translation lookup.
- Permission option `value` is the stable technical name (e.g. `identity.users.update`); `label` comes from stored `permissions.alias_name`.
- Any unknown Select key causes `422`; **any unauthorized requested key denies the entire request with `403`**, no partially returned options.
- Each Select Provider authorizes based on its purpose. A User-creation form needing role choices must not gratuitously require the independent permission to view the entire role-management screen.

## 9. HTTP contracts, errors and sensitive mutations

All module APIs use `/api/v1`, `camelCase` request/Resource fields, Arabic translated error/success messages and the single shared response envelope:

- Success JSON: `success`, `message`, `data`; every successful GET/login/logout has `message: ""`.
- Failure JSON: `success`, `message`, `errors`, with no extra `data`; field validation errors use `camelCase`.
- Typical statuses: `200` read/update/login/logout, `201` create, `401` no authentication, `403` missing permission/forbidden target/inactive auth context, `404` missing or out-of-visibility record, `409` protected business-state conflict (e.g. linked User/Role, last Manager), `422` invalid fields, `429` login throttling, and relevant CSRF `419` mapping as finalized in Auth.
- `PUT /users/{user}` accepts complete ordinary mutable fields and a **deliberately optional** `password` plus `passwordConfirmation`. No separate `/users/{user}/password` endpoint exists.
- Preserve `X-Request-ID` correlation for Laravel-handled requests. Write Actions/transactions own mutations; thin controllers, Form Requests, Policies and explicit Resources enforce boundaries.

## 10. Data integrity and security acceptance scenarios

The feature specs and plans must concretize migrations, payloads, role/permission inventories and actual installed package-version behavior. At minimum, test:

1. Preserve the original letter case of stored `username` and use **case-sensitive MySQL-enforced uniqueness and Login**: `Mohamed.Admin` and `mohamed.admin` may both be created and log in to separate accounts with their exact respective case; the same exact username cannot be duplicated, including by concurrent writes or on inactive Users. Nullable `email` and `phone` each allow multiple NULLs but enforce unique non-NULL values at database level and reject concurrent collisions. **Email preserves entered case yet is unique case-insensitively**, so `Ahmed@Gmail.com` and `ahmed@gmail.com` cannot both be assigned; **Phone accepts exactly 11 digits only**, is stored as a string (including leading zeros) and remains nullable/unique when entered, without `+20` normalization or extra prefix validation.
2. First Manager one-time bootstrap truly establishes **User ID 1**, refuses **any nonempty `users` table** (even a different/inactive ID) and refuses missing/incomplete seeded Roles/Identity permissions/initial Manager grants **without any data mutation or auto-seeding**. A second or concurrent bootstrap fails safely; an empty table with non-1 next ID fails rather than silently rewriting IDs. Routine reseeding independently preserves existing credentials, grants and aliases.
3. Cookie/CSRF handshake, session regeneration, correct credentialed browser flow, 12-hour **idle** expiry, Logout, and invalid session handling.
4. Wrong username/password indistinguishable in public Login error; five failed attempts/minute triggers one-minute throttle with no permanent lock.
5. Personal Profile password change requires current password; Users PUT missing/empty password never changes it; administrative reset for **another** User needs `identity.users.update`, not their old password.
6. Changing a User password invalidates appropriate old sessions; no hashes or secrets in Resources, audit or error logs.
7. User and role active-state changes block the very next newly protected request; roleless/multi-role/direct-permission anomalies fail closed.
8. User ID 1 cannot be deleted/deactivated by anybody, updated by another actor, or have their password reset by another actor; own permitted edits and old-password Profile change behave correctly.
9. More than one Manager is permitted; an active custom-role User holding **all applicable essential permissions** (six before Employees cutover, nine after) counts as a viable admin; any change leaving zero viable paths fails safely and race-free even if User ID 1 remains.
10. Users PUT changes role/status/password only as authorized; `identity.users.delete` stays independently permissioned.
11. Hard delete of an unlinked non-founding User succeeds with audit history preserved; linked User fails `409` and retains records; a creation-audit event alone does not incorrectly block deletion.
12. Seeded `manager`/`reception` cannot be deleted/deactivated; unassigned custom Role can be deleted; assigned custom Role (including inactive User assignment) cannot; deleting Role does not delete Permission definitions.
13. Role `index/store/show/update/delete` permissions work independently; `identity.roles.update` may grant predefined permissions not held by the actor, but cannot remove last viable management.
14. Concurrent grant revocation, role assignment/deletion, activation changes and the Spatie permission cache do not leave a committed forbidden grant usable in a subsequent request.
15. **When the deferred Audit feature is delivered**, mandatory audit-write failures roll back protected mutations and deleted actors/targets retain interpretable history; these tests are **out of scope for Feature 01**.
16. Select Registry request with unknown key returns `422`, forbidden key returns all-or-nothing `403`, and legitimate role options use stored names and permission options use stored aliases.
17. API envelopes, Arabic safe errors, `camelCase` serialization, target authorization and DB foreign-key restrictions are consistent with shared standards.

**Verification gate:** PHPUnit (Feature/Integration), real MySQL 8 for locking/uniqueness/cache races, Laravel Pint, and GitHub Actions checks when configured. This reference owns requirements, not standalone execution proof; exact implementation/test evidence is tracked in each Feature's tasks.md and live PR checks.

## 11. Planned feature decomposition and approval gates

Feature ordering is based on dependencies; each substantial feature gets separately approved `spec.md`, `plan.md` and `tasks.md` before code, in its own later branch/PR to `develop`:

1. **Identity Core & RBAC Foundation:** canonical User model, Spatie migrations and constraints, active role/account foundation, approved permission catalogue and seeders, secure first-manager bootstrap, and last-admin guard. **No Audit table, writer or read API in this feature.**
2. **Authentication:** Sanctum Cookie/CSRF, login, logout, me, Profile password, throttling, idle/session invalidation and tests.
3. **Users Management:** list/show/create/PUT/delete, special ID-1 protection, conditional deletion and status/role changes. Its dependency rules must remain safe even while the Audit feature is deferred; any later audit integration is separately planned.
4. **Roles & Permissions Management:** five independent Role capabilities, role CRUD, assignments, fixed catalogue editing, active flags, cache and last-admin race safety.
5. **Shared Audit Logs (deferred; separate approval):** shared append-only Audit storage and writer for authorized modules, Identity-scoped audit read API, filtering, historical display, atomicity and API/DB tests. **Not a prerequisite for drafting Feature 01**, but an explicitly acknowledged production-control gap until implemented; its exact implementation order before live administration must be revisited.

**Do not implement speculative employee, child, payment or attendance permissions within Identity.** Their owning specs approve exact technical names and initial Reception mappings. A later frontend implementation must finalize actual deployment origins/cookie settings without changing the approved Sanctum Cookie approach.

## 12. Open technical details (not new business decisions)

The subsequent feature specs/plans must verify the installed Laravel 12, Sanctum and Spatie package versions and define the exact table/index shape, unique username implementation, database-session schema/configuration, race-safe all-session invalidation mechanism, CSRF `419` JSON mapping, Role name validation and protected permanent names, complete initial role-to-permission mapping, last-viable-essential permission set/lock strategy, and exact request/Resource/filter contracts. **The shared Audit table, writer, historical actor/target preservation model and its tests belong to the deferred Audit feature**, while future per-module protected deletion dependencies still need explicit planning.

These implementation details must respect the approved rules above. If an actual conflict with a previously approved standard emerges, update the owning source explicitly through the documented review process; do not silently loosen invariants.

### Approved Avatar follow-up (2026-11-25)

At most one scalar uploaded `avatar` after native PHP parsing; reject visible arrays/additional fields and invalid retained uploads; collapsed raw duplicates/mixed parts and masked earlier errors are outside detection guarantee. Stronger format-aware JPEG segment/scan and actual EOI, PNG chunk/CRC/IEND, WebP RIFF/chunk/static validation before bounded GD decode and canonical re-encode. No universal polyglot claim. T03/T04 preliminary feasibility passed on PHP8.2.36/GD2.3.3, isolated [run 45652182251](https://github.com/m-hassan00096/kids-area-api/actions/runs/45652182251), actual logs reviewed. Preliminary feasibility evidence is historical; current gates tracked in tasks.md.
