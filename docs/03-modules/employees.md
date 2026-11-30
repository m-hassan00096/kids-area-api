# Employees — Module Reference

> Status: FS01–FS08 and TP01–TP10 discussion approved; written module/spec/plan and 40-task breakdown prepared for review on documentation PR #22. 0/40 tasks completed; 20 ACs Not Run. No Employees implementation. Explicit documentation merge and separate implementation authorization required. See [spec](../../specs/employees/employees-core/spec.md), [plan](../../specs/employees/employees-core/plan.md), [tasks](../../specs/employees/employees-core/tasks.md).
> Baseline: develop `a355c8dc1ca2ec82b3deb6a3d5d74abd0751ffc2`, People F02 merged and verified in PR #21. Delivery order: Employees Core before Groups/Schedules/Class Generation.
> Sources: [Project Overview](../00-overview/project-overview.md), [Backend Architecture](../01-architecture/backend-architecture.md), [Identity](identity.md), [API](../02-standards/api-standards.md), [Database](../02-standards/database-standards.md), [Permissions](../02-standards/permissions-standards.md), [AI Workflow](../02-standards/ai-workflow-rules.md).

## 1. Purpose and scope

Employees owns job titles, employee records and employment contract history. Keep the solution simple: one location, one job per employee, an optional individual login, ordinary CRUD, no speculative relationship tables, no duplicated authentication subsystem. Job titles are not Identity roles or permissions. Employment pay type does not determine attendance mode.

| Feature | Scope |
|---|---|
| F01 — Employees Core | Jobs, employee general information, optional login account creation/editing from the employee, status lifecycle and read/select contracts |
| F02 — Employment Contracts | Effective-dated compensation terms and contract history, future feature review |

F01 does not implement shifts, attendance, schedules, class delivery, leave, deductions, payroll calculation/payout, Finance posting, trainer assignment, frontend implementation, public file access other than the explicitly approved Employee photo exception, generic HR/audit infrastructure, queues, scheduler, Redis, or new dependencies. Workforce owns shifts/attendance and operational schedule changes. Activities owns group/class scheduling and trainer assignments; Payroll owns compensation calculations and approved snapshots; Finance owns actual payments.

## 2. Jobs

- Independent management screen with list, detail, create, update and conditional delete. Name required, trimmed nonblank, maximum 255 characters, unique among all retained jobs including inactive ones. Exact MySQL collation/equality behavior is a plan verification gate.
- New job active by default. Ordinary full update includes name and integer status (0 inactive / 1 active). A job may be renamed. It cannot be deactivated or deleted if any employee references it, including inactive employees. Reactivation allowed. No cascade or automatic employee reassignment. Check under lock and enforce restrictive FK.
- Assignment Select returns only active jobs. Validate eligibility at actual employee create/update. No connection to technical roles, permissions or pay type.

## 3. Employee general information

Each employee has one required job and zero or one login account. Multiple employees may share a name, but a supplied phone is unique even among inactive employees. Use nullable uniqueness, not empty-string uniqueness. Employee can exist before any account or contract. No gender, birth date, national ID, employee code, stored age, salary, stored hire date or soft-delete field is introduced.

| DB field | Public field | Rule |
|---|---|---|
| id | id | Unsigned BIGINT primary key |
| job_id | jobId / job | Required job FK; active selection |
| user_id | account.userId (authorized detail only) | Nullable unique FK to Identity users.id; server-managed, never client-selected in ordinary edit |
| name | name | Required nonblank UTF-8, max 255, trimmed; names may repeat |
| phone | phone | Optional string, exactly 11 ASCII digits when supplied; unique including inactive; preserve leading zeros, no extra prefix rule |
| address | address | Optional max 500 characters |
| photo_path | photo | Optional generated employee-photo reference; expose only the approved public image URL, never a raw server filesystem path |
| attendance_type | attendanceType | Required integer enum SHIFT=1, CLASS=2 |
| notes | notes | Optional max 2000 characters |
| is_active | isActive | Integer 0/1, default 1 |
| created_at, updated_at | — | Ordinary internal timestamps |

Job table: id, name, is_active, created_at, updated_at. Employee table above. Two proposed new tables only. Unsigned BIGINT FKs, unique nullable user_id/phone (and generated photo reference as appropriate), restrictive delete rules, CHECKs for representable enum/boolean/length invariants. Exact types, lengths, indexes, collations and migration names belong to F01 plan and actual MySQL evidence. No cross-entity phone uniqueness with Customers, Guardians or unrelated Identity accounts. Do not automatically match persons by name/phone.

Attendance type is per employee, independent of job and pay. SHIFT = 1 (operational shift attendance), CLASS = 2 (actual class attendance). Schedules are not salary contracts; Workforce will own fixed/variable shifts and day-specific overrides, preserving past attendance facts. Future changes of attendance type must not reinterpret historical evidence; downstream owner rules are required before those features go live.

## 4. Employee lifecycle

- New employee is active; no client-supplied user_id or arbitrary initial status override. Ordinary edit updates general data including job, attendance type and isActive. Changing job requires an active destination. Update name and linked account display name coherently; phone/image are employee-owned.
- Stop an employee: atomically stop any active linked login, invalidate its sessions using existing Identity rules, and preserve all historical records. Do not remove role/account/employee. Re-enabling the employee does not automatically enable the account. Do not create or activate a login for an inactive employee. Reject protected/unauthorized transitions without partial change.
- Delete only an employee without a linked account or protected contract/attendance/activity/payroll/history dependency. Actual future owner modules must add real FK/guard/tests when they introduce references; no dummy dependency tables. Otherwise deactivate. Delete never implicitly deletes a User, contract, job or history. Use restrictive relationships, no cascade deletion of business history.
- Keep protected data reads/write permissions separate. With a linked active login, a deactivation requires employee update and Identity user update authority (also revalidate both in the transaction). Do not permit an HR-only operator to disable an account via ordinary employee PUT.

## 5. Login account tab and Identity boundary

The UI has two separate Tabs: General Information and Login Account. Save general data first, then optionally create the account for the saved employee; independent saves and permissions. An employee with an account can edit login details and its status. No separate ordinary Users Management screen, no existing-user picker, no auto-created account when employee is registered. No second account, account relink/delete/unlink workflow in F01. Employee photo and phone only in the general tab; login tab uses username, email (optional), active role, password/confirmation on creation, optional new password on edit, and account status on update. No plaintext/password hash, auth_version, session identifiers or role grants returned.

Identity remains owner of the canonical User, authentication, passwords, roles, sessions and access invariants. Reuse installed Actions/validation/Argon2id/credential revocation and common manager-row serialization. Existing create/update Actions presently own an outer transaction; adapt shared Identity-owned internals to a single enclosing business transaction for employee/account linkage, not nested independent commits or direct Employee writes to Identity tables. Account creation and employee linkage are atomic; duplicate account creation is rejected even under concurrency; failed creation/link leaves neither an orphan nor changed employee. Validate current role/employee/session under lock, preserve exact username/email/role/password rules and self-reset prohibition.

Employee is the authoritative personal record. Keep existing required users.name as a synchronized display projection; set from employee on account creation and maintain on employee rename, not from a separate input in account tab. Do not copy phone/photo into new linked User records. Existing users.phone/avatar_key remain for compatibility and standalone founding account; no destructive migration or duplicate image copies. Account responses must not silently expose unrelated Identity private fields.

**Approved FS03–FS05 target (effective only after reviewed F01 implementation and rollout):**
- Founding User ID 1 remains standalone and cannot link to Employee. Keep existing one-time bootstrap and protected own account detail/update/private avatar routes for that user only, with the same permissions and Profile password flow. No ordinary standalone Users screen.
- Retire GET /users, POST /users, DELETE /users/{user}. Restrict GET/PUT /users/{user} and GET /users/{user}/avatar to founder actor + founder target, with existing authorization; no linked-account bypass. Keep the catalogue permission identity.users.delete as an inactive/reserved operation definition for compatibility, not a deletion route. Preserve other Identity data and existing Select providers; userFilterRoles is retained for compatibility but is not needed by Employees UI. Authentication, roles, permission catalogue mechanics and Profile password behavior remain.
- Existing non-founder standalone accounts are a rollout gate: inventory and require a separately reviewed resolution before cutover. No automatic linking, employee creation, deletion, disabling or guessing by name/phone. Fresh test installs contain only founder until employee-based account creation. Do not perform real account/data operations in this feature review.
- At cutover extend last viable administrative path from existing six essentials to nine: add employees.employees.index, employees.employees.show, employees.employees.store. Preserve all six Identity essentials, role-name-independent predicate, existing manager-row lock and founder protections. Provision new definitions/Manager-only grants through a reviewed atomic one-time process, verify nine-capability viability before activating target behavior; refuse unsafe upgrade, never restore unrelated revoked grants automatically. Technical activation/upgrade sequence and historical baseline compatibility require plan approval.
- Name synchronization is an Employee-owned display projection only: ordinary employee update may update linked users.name through a narrow Identity-owned operation in the same transaction, without granting credential/account-role privileges; linked founder prohibited. Other User changes require Identity permission and protections. No direct general-purpose User write from Employees.

## 6. List, detail and write contracts

Employee list: photo, name, phone, job, attendance type, active status and actions. No salary, account credentials/details, address, notes, timestamps or stored hire date in rows. Filter search by name OR phone (literal bound search), exact jobId, attendanceType, isActive; default newest first, name sorting and stable tie-break. Installed Spatie Query Builder, positive page, default 15, valid oversize perPage clamped 100, allowlists, no N+1. Use explicit Resource fields.

List item shape:

```json
{
  "id": 12,
  "name": "Example Employee",
  "phone": "01000001234",
  "job": {"id": 3, "name": "Reception"},
  "attendanceType": 1,
  "photo": null,
  "isActive": 1
}
```

Photo is a direct public image URL string or null in both list and detail, not hasPhoto or a server filesystem path. The user explicitly approved this employee-photo-only exception to private-by-default storage. Detail includes ordinary fields plus authorized login account projection; no independent GET account. With identity.users.view, account is null if absent, or {userId, username, email, role: {id, name}, isActive} using existing Identity boolean account flag; preserve role anomaly/visibility protections. Without account view permission omit account rather than misrepresenting unauthorized data as absent (approved FS05 visibility rule). No account payload in list. Jobs list/detail exposes id/name/isActive; table lists paginate. Employee create returns minimal data {id: newId} (approved FS06, needed for opening independent account tab); other ordinary writes data: []. Exact required/nullable/omitted fields, phone normalization, multipart transport and errors in F01 spec.

## 7. Routes and capabilities

All routes /api/v1, stateful Sanctum, active staff/role/session and CSRF, existing ApiResponse, Arabic localized messages, camelCase API, snake_case DB, exact permissions before private lookup; fresh authority and current state under locks for writes. Ten new independent permission definitions, Manager default only, no role-name bypass; custom roles supported. No separate status permissions because status is part of ordinary update. No automatic grant by ordinary reseeding. Use the existing additive one-time catalogue provisioning flow after reviewed plan.

| Method | Path | Permission |
|---|---|---|
| GET | /jobs | employees.jobs.index |
| GET | /jobs/{id} | employees.jobs.show |
| POST | /jobs | employees.jobs.store |
| PUT | /jobs/{id} | employees.jobs.update |
| DELETE | /jobs/{id} | employees.jobs.delete |
| GET | /employees | employees.employees.index |
| GET | /employees/{id} | employees.employees.show; account projection separately requires identity.users.view |
| POST | /employees | employees.employees.store |
| PUT | /employees/{id} | employees.employees.update; linked active account deactivation additionally identity.users.update |
| DELETE | /employees/{id} | employees.employees.delete |
| POST | /employees/{id}/account | identity.users.create AND employees.employees.show |
| PUT | /employees/{id}/account | identity.users.update AND employees.employees.show |

12 business route definitions; no /jobs/{id}/status, /employees/{id}/status, independent GET account or dedicated GET /employees/{id}/photo. Account mutations additionally require employees.employees.show, checked before target lookup and under the mutation lock. No standalone account delete, arbitrary userId or independent photo write. Legacy Identity route changes are approved target behavior in section 5; image delivery is direct public URL only. Net expected +9 route definitions relative to current 37 (46 total), subject to actual route-list/cache verification in implementation.

## 8. Images and privacy

Employee owns optional photo, including when no account exists. Create/update upload uses multipart/form-data, one static JPG/JPEG/PNG/WebP <=2 MiB; reuse already implemented shared neutral normalization (bounded input <=2048 per axis/area, output <=512, re-encode/remove metadata, no upscale). Retain on omission, explicit replacement/removal through general edit. Safe immutable generated filenames, ownership references, and known-commit/rollback cleanup; unknown outcome must retain possibly referenced files. No duplicated User photo.

**Explicitly approved FS02 correction (2026-11-29):** Return a directly browser-loadable image URL string or null as `photo` in both Employee list and detail. Use publicly accessible employee-photo storage as the narrow feature-level exception permitted by API Standards §12.1. No dedicated API image GET, no `?photo=1`, no binary image/base64 in JSON, no separate upload endpoint, no generic media system. Anyone possessing the image URL can view it without authentication; user approved this consequence. Only employee profile photos are included in this exception. Other Identity, People (including child photos), contracts, payroll and sensitive attachments keep their existing private storage/access policies.

Implementation plan must select a narrowly scoped public photo directory, opaque generated filenames (not employee names, phones or sequential IDs), no directory listing, non-executable static image content, bounded validation and canonical image re-encoding, and safe replacement/removal cleanup with cache limitations. Never expose raw server paths or unrelated private files through the public web root/symlink. Upload/replace/remove and Employee JSON remain permission-protected. Public URL possession is not an authorization boundary; replacement/deletion cannot recall copies already downloaded or cached. Include this public-photo directory with the daily DB/private-file backup and isolated restore verification. Exact hosting serving setup and fault/backup tests belong to the approved technical plan.

## 9. Select Registry

Use /api/v1/selects?selects=jobs,attendanceTypes,employeeStatuses,jobStatuses,roles. All authorized before reads, one to five keys, complete eligible options, value/label only, no option cap or pagination, stable order. Four new providers; reuse existing roles (active web roles, existing Identity authorization). jobs active only, numeric id and name, deterministic name/id; attendanceTypes SHIFT/CLASS Arabic labels; employeeStatuses/jobStatuses 0/1 Arabic labels. Exact provider allowlists by purpose in spec: jobs for employee create/update/index filter; static attendance/status providers for relevant views/writes, no grant to unrelated actors. Existing roles provider unchanged unless separately reviewed. No users Select, no speculative trainers/employees Select before owning Groups/Workforce requirements. Inactive details remain visible when authorized; eligibility rechecked at save.

## 10. Contracts and downstream rules (F02, deferred)

Already approved project rules: monthly fixed, per actually delivered class, or fixed plus per-class compensation; required start date, optional end date; preserve effective-dated history and prevent overlapping applicable terms. Material pay change makes a new effective-dated contract/version. No pay columns on employees. Hire date is derived automatically from earliest contract start; before first contract null, no persisted hire_date. No contract tables or salary calculation in F01. Review exact dates, end-date semantics, future-dated contracts, pay amounts, corrections, rehire/history, proration, eligibility and permissions separately. Keep shift assignment and schedule changes in Workforce, not inside salary contract. Trainers may have fixed pay yet class-based attendance; do not infer compensation from job or attendance type. Payroll snapshots remain immutable and use effective terms and actual delivery; Finance records actual payout.

## 11. Acceptance review and delivery gates

All F01 criteria Not Run; exact traceable tests belong to feature spec/plan/tasks. Cover:
- Unique job name, default active, rename/state full PUT, referenced job deactivation/delete conflicts including inactive employees.
- General employee create/edit without account, nullable unique phone, job eligibility, photo input/replace/removal, authenticated write permissions, direct public photo URL or null, no exposure of other private files, valid enum and exact output.
- Optional account create/edit via employee, duplicate concurrent creation, atomic rollback/no orphan, name projection, no credential leak, protected founder and last viable administration, disabled employee cannot acquire active account.
- Atomic employee and account deactivation with session revocation, reactivation independent, protected deletion, fresh effective authority under races.
- List/detail/filter/pagination/Select contracts, no N+1, independent permissions and all-or-nothing lookups, safe Arabic errors and privacy. Native MySQL constraints/concurrency/fault tests, real HTTP session/CSRF, performance measurement, locked Composer/Pint/route cache and previous feature regression.
- Existing historical migrations and dependencies unchanged; real guarded MySQL 8 and synthetic fixtures only. No production data, migration, grants, hosting operation or deployment approval implied.

Next: review the written F01 tasks.md and complete documentation PR review. Identity/permissions target supersession is documented in their owning references. The technical cutover and public photo serving/backup are planning and release gates. Merge documentation only with explicit approval; implementation on separate feature branch after separate authorization. Keep F02 contracts and other modules deferred.
