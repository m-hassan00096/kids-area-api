# Employees F02 — Employment Contracts Specification

> Status: Approved and implemented F02 backend, 24/24 ACs verified at exact CI #274 head 11414c6; PR #26 explicitly approved and merged to develop c3488000c9d90c27ef4783d46998a3958274eb8e, merged tree identical. 32/32 tasks verified. Native test-only mitigation passed; previous native cause unresolved. No production authorization.
> Sources: [Employees](../../../docs/03-modules/employees.md), [F01](../employees-core/spec.md), [API](../../../docs/02-standards/api-standards.md), [Database](../../../docs/02-standards/database-standards.md), [Permissions](../../../docs/02-standards/permissions-standards.md), [Workflow](../../../docs/02-standards/ai-workflow-rules.md).

## 1. Scope and stories
An authorized operator manages contracts in the third tab of saved Employee detail, independently of general data and Login Account. No standalone contracts screen. Employee can exist without account or contract. UI behavior is an acceptance example, not frontend implementation. Employees owns terms; Workforce owns shifts, attendance/leave; Activities owns classes, trainer assignment and actual delivery; Payroll owns computation, deductions, proration and immutable approved snapshots; Finance owns payout. No inference of pay from job or attendance type. No posting, attachments, audit/change history, historical correction, notifications, scheduler, Redis, additional infrastructure or packages. Future downstream owner features must add real FK/guards/tests and protect approved payroll; no placeholders or claim of implemented payroll protection.

## 2. Functional requirements
| ID | Rule |
|---|---|
| FR01–02 | Employee detail tab; optional contract/account. |
| FR03–04 | Integer types FIXED_MONTHLY=1, PER_CLASS=2, FIXED_PLUS_CLASS=3. Required relevant positive exact DECIMAL(12,2) strings; unused amounts null. |
| FR05–07 | Required startDate, nullable endDate, inclusive calendar dates in configured business timezone; end >= start, one-day and gaps allowed, no overlap per employee; historical nonoverlapping and future creation allowed. |
| FR08–09 | Confirmed replacement of a currently active open contract only; new start strictly later than old start and not before business today; old end = new start minus one calendar day. Reject finite or other overlapping contracts, stale or mismatched confirmation. Both writes atomic. Material pay change after start requires a new contract. |
| FR10–11 | Future contracts may change type, amounts, start/end, notes, provided new start >= today, no overlap. Started contracts (including expired) only notes editable. No historical correction. |
| FR12–13 | Terminate only currently active contract, required nonblank reason and last day >= today, strictly shorten existing finite end or close open contract. No extension, reopen, past termination. Confirmed replacement starting today may close predecessor yesterday as explicit exception. |
| FR14–15 | Hard delete only upcoming contract without protected dependencies, version checked. Never reopen predecessor automatically; resulting gap permitted. |
| FR16–18 | Employee with any retained contract cannot be deleted. Create requires active employee; stopping employee does not terminate contract; account and contract independent. |
| FR19–20 | hireDate on employee detail only = minimum retained startDate, null without contracts, includes future-only start; rehire same employee retains earliest date. Status derived per business date: UPCOMING=1 if start > today; ACTIVE=2 if start <= today and end null or >= today; EXPIRED=3 otherwise. No persisted status. |
| FR21–23 | Integer version starts at 1; actual mutation increments once; unchanged save retains version; stale mutation rejects 409. Require current authorization and authoritative state under locks; no concurrent overlapping terms. |
| FR24–25 | Standard pagination, filtered reads, select registry; no salary outside authorized contract endpoints and no financial movement. |

Final review approved: for an inactive employee no new contract and no changes to upcoming contract compensation type, amounts, start/end dates. Notes-only edits remain allowed for all contracts (including upcoming for inactive employees); eligible termination/deletion and authorized reads remain allowed. This never automatically changes or ends a contract or reopens a predecessor. Enforce current employee status and contract state under locks.

## 3. API contract
All paths under /api/v1/employees/{employee}/contracts, with positive numeric employee and contract identifiers, scoped lookups after authorization. Stateful session/CSRF and active staff role. No alias or independent contract screen route.
| Method / suffix | Capability (all additionally employees.employees.show) |
|---|---|
| GET / | employees.contracts.index |
| GET /{contract} | employees.contracts.show |
| POST / | employees.contracts.store |
| PUT /{contract} | employees.contracts.update |
| DELETE /{contract} | employees.contracts.delete |
| POST /{contract}/terminate | employees.contracts.terminate |

Create JSON {compensationType,monthlySalary,classRate,startDate,endDate,notes}; relevant amounts required, unused null; nullable endDate/notes. Example:
```json
{"compensationType":3,"monthlySalary":"4000.00","classRate":"150.00","startDate":"2027-01-01","endDate":null,"notes":null}
```
Optional closePreviousContract object {id,version,reason}; only valid for actual eligible overlapping predecessor, requires terminate capability as well as store. Confirming without a matching current eligible predecessor is conflict; no silent retarget. Missing confirmation for eligible overlap returns stable 409 code prompting refresh/confirmation; expose no predecessor amounts or private detail to a write-only operator; UI can obtain predecessor ID/version via authorized list/detail. Reason required nonblank after trimming, max 2000 Unicode characters; optional notes nullable, trimmed, blank normalized to null, max 2000 Unicode characters. No automatic close of finite, future or multiple overlapping terms. Never silently change unrelated contracts. Future replacement may leave previous contract with finite end even if next deleted.

Upcoming contract of an active employee: full ordinary contract fields + version, or notes/version only for notes-only edit. Upcoming contract of an inactive employee and started contracts: only notes/version; reject attempts to change protected fields with 409. Determine the allowed shape and actual state under locks; a stale full-form submission after the start date or employee deactivation must not modify protected fields. Reject unknown/disallowed fields, employeeId or actor/status overrides, malformed arrays, files, coercion, unsupported query keys, invalid date strings, excess decimal precision/range. Terminate JSON {endDate,reason,version}; DELETE ?version=3 (no body). Validation 422; state-dependent immutability/overlap/version 409. Date range inclusive; evaluate today once per authoritative operation after locks (and once per read snapshot). No Idempotency-Key requirement; after unknown commit refresh state before retry, no automatic replay.

List item exactly {id,compensationType,monthlySalary,classRate,startDate,endDate,status,version}; detail adds notes,terminationReason. Monetary values canonical two-decimal strings or null. GET success message ""; data.items and data.pagination {total,currentPage,perPage,lastPage}; GET detail data object. All mutations data [], POST create 201, others 200 with Arabic translations. No actor IDs, timestamps, raw attributes or changes history. Existing employees GET list unchanged; GET detail adds hireDate only after F02 activation; until then preserve the exact F01 response without hireDate. Account visibility unchanged. A missing or inconsistent activated schema must fail safely, not silently hide data.

Filters filter[compensationType], filter[status], filter[startDateFrom], filter[startDateTo] inclusive on start dates; allow sort id/-id/startDate/-startDate, default start_date DESC,id DESC; stable ID tie-break; page positive default 1, perPage positive default15 clamp >100 to100. Reject invalid/unknown input. No N+1. No salary in general employee list/detail, selects, Auth/Me or logs.

Select keys compensationTypes and contractStatuses through current registry, integer values/Arabic labels: 1 راتب شهري ثابت, 2 أجر بالحصة, 3 راتب ثابت + أجر بالحصة; status 1 مستقبلي, 2 ساري, 3 منتهي. Proposed reviewed-plan allowlists: employee show AND at least one contract index/show/store/update for compensation types; employee show AND contracts.index for status. Existing all-key authorization before execution, 1–5 distinct keys, no cap/pagination, array of label/options, empty GET message.

## 4. Errors and security
Existing Arabic ApiResponse/global handler, no data in failure, optional errors.code. 401 unauthenticated, 403 denied (before lookup), 404 missing/scoped target, 419 existing CSRF, 422 malformed fields, 409 current-state conflicts (candidate CONTRACT_OVERLAP, CONTRACT_CONFIRMATION_REQUIRED, CONTRACT_VERSION_CONFLICT, CONTRACT_STATE_CHANGED, EMPLOYEE_REFERENCED), 503 known temporary DB failure or uncertain outcome per existing boundary; 500 unexpected. No raw SQL/bindings/request or pay in logs. Cache-Control private, no-store. Fresh authority/session under existing mutex, conditional dual permission before target mutation. Manager-only initial six grants, custom roles, no role bypass or reset of revoked grants, nine essentials unchanged.

## 5. Acceptance criteria (backend)
| ID | Acceptance evidence required | State |
|---|---|---|
| AC01 | Three compensation types created correctly | Passed (#267) |
| AC02 | Invalid types/amounts/null combinations rejected | Passed (#267) |
| AC03 | Inclusive dates, one day, invalid ranges | Passed (#267) |
| AC04 | Historical gaps/future creation, no retroactive replacement | Passed (#267) |
| AC05 | Open/finite boundary overlap rejected | Passed (#267) |
| AC06 | Explicit ID/version/reason confirmation, eligible atomic replacement | Passed (#267) |
| AC07 | Replacement failure rolls back predecessor | Passed (#267) |
| AC08 | Upcoming edits, inactive employee notes-only rule and overlap/date safeguards | Passed (#267) |
| AC09 | Started financial fields immutable, notes only | Passed (#267) |
| AC10 | Active termination, reason, no backdate/extension | Passed (#267) |
| AC11 | Upcoming hard delete only, no reopening | Passed (#267) |
| AC12 | Employee referenced deletion blocked, FK and race | Passed (#267) |
| AC13 | Employee/account/contract independence; inactive creation and financial/date edits denied | Passed (#267) |
| AC14 | Earliest hireDate including future, null and rehire | Passed (#267) |
| AC15 | Derived status/timezone boundaries | Passed (#267) |
| AC16 | Version conflict, actual/no-op increment behavior | Passed (#267) |
| AC17 | All permissions including compound, fresh revocation | Passed (#267) |
| AC18 | Scoped IDs, exact resources, no salary leakage | Passed (#267) |
| AC19 | All filters/sorts/pagination, stable ties | Passed (#267) |
| AC20 | Registry keys/values/auth/mixed denial | Passed (#267) |
| AC21 | Actual concurrent independent MySQL connections | Passed (#267) |
| AC22 | Named constraints and populated forward migration | Passed (#267) |
| AC23 | Query plans, bounded reads, measured performance | Passed (#267) |
| AC24 | Full regression, Pint, route cache, Composer and exact-head CI | Passed (#274; merged tree verified; earlier failures retained) |

Final V1 scope review (2026-12-01): user agreed to continue with the approved current design after the independent termination-provenance limitation was disclosed. Retain termination reason, creator and last editor/timestamps only. Later notes changes may replace the last editor/time; do not claim separate termination actor/time or audit/change history. Preserve reason and effective end during notes edits. No additional fields or audit infrastructure.

No audit/control-compliance claim: actor/last editor and timestamps are not before/after history. Deployment, real migrations/grants/backups/restore not authorized. Documentation approval/merge and separate implementation authorization were completed before PR #26. See final exact implementation evidence; verify the documentation-only reconciliation head and obtain explicit final implementation merge approval.
