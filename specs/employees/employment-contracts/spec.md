# Employees F02 — Employment Contracts Specification

> Status: conversation decisions reviewed 2026-11-30; written documentation draft for review. No implementation, AC01–AC24 Not Run. Baseline develop 41876814d26cf59f1e26698db98ed8fc0c96afc7, merged F01 PR #23. PR #24 handoff remains separate/unmerged.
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

Review detail: prior task review proposed prohibiting financial edits of upcoming contracts for inactive employees; not explicitly resolved independently. For written review propose this rule while allowing notes, eligible termination/deletion and history; flag for confirmation before implementation.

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
Optional closePreviousContract object {id,version,reason}; only valid for actual eligible overlapping predecessor, requires terminate capability as well as store. Confirming without a matching current eligible predecessor is conflict; no silent retarget. Missing confirmation for eligible overlap returns stable 409 code prompting refresh/confirmation; expose no predecessor amounts or private detail to a write-only operator; UI can obtain predecessor ID/version via authorized list/detail. Reason required nonblank. No automatic close of finite, future or multiple overlapping terms. Never silently change unrelated contracts. Future replacement may leave previous contract with finite end even if next deleted.

Future PUT full ordinary contract fields + version; started PUT only notes/version. Reject unknown/disallowed fields, employeeId or actor/status overrides, malformed arrays, files, coercion, unsupported query keys, invalid date strings, excess decimal precision/range. Terminate JSON {endDate,reason,version}; DELETE ?version=3 (no body). Validation 422; state-dependent immutability/overlap/version 409. Date range inclusive; evaluate today once per authoritative operation after locks (and once per read snapshot). No Idempotency-Key requirement; after unknown commit refresh state before retry, no automatic replay.

List item exactly {id,compensationType,monthlySalary,classRate,startDate,endDate,status,version}; detail adds notes,terminationReason. Monetary values canonical two-decimal strings or null. GET success message ""; data.items and data.pagination {total,currentPage,perPage,lastPage}; GET detail data object. All mutations data [], POST create 201, others 200 with Arabic translations. No actor IDs, timestamps, raw attributes or changes history. Existing employees GET list unchanged; GET detail adds hireDate only; account visibility unchanged.

Filters filter[compensationType], filter[status], filter[startDateFrom], filter[startDateTo] inclusive on start dates; allow sort id/-id/startDate/-startDate, default start_date DESC,id DESC; stable ID tie-break; page positive default 1, perPage positive default15 clamp >100 to100. Reject invalid/unknown input. No N+1. No salary in general employee list/detail, selects, Auth/Me or logs.

Select keys compensationTypes and contractStatuses through current registry, integer values/Arabic labels: 1 راتب شهري ثابت, 2 أجر بالحصة, 3 راتب ثابت + أجر بالحصة; status 1 مستقبلي, 2 ساري, 3 منتهي. Proposed reviewed-plan allowlists: employee show AND at least one contract index/show/store/update for compensation types; employee show AND contracts.index for status. Existing all-key authorization before execution, 1–5 distinct keys, no cap/pagination, array of label/options, empty GET message.

## 4. Errors and security
Existing Arabic ApiResponse/global handler, no data in failure, optional errors.code. 401 unauthenticated, 403 denied (before lookup), 404 missing/scoped target, 419 existing CSRF, 422 malformed fields, 409 current-state conflicts (candidate CONTRACT_OVERLAP, CONTRACT_CONFIRMATION_REQUIRED, CONTRACT_VERSION_CONFLICT, CONTRACT_STATE_CHANGED, EMPLOYEE_REFERENCED), 503 known temporary DB failure or uncertain outcome per existing boundary; 500 unexpected. No raw SQL/bindings/request or pay in logs. Cache-Control private, no-store. Fresh authority/session under existing mutex, conditional dual permission before target mutation. Manager-only initial six grants, custom roles, no role bypass or reset of revoked grants, nine essentials unchanged.

## 5. Acceptance criteria (backend)
| ID | Acceptance evidence required | State |
|---|---|---|
| AC01 | Three compensation types created correctly | Not Run |
| AC02 | Invalid types/amounts/null combinations rejected | Not Run |
| AC03 | Inclusive dates, one day, invalid ranges | Not Run |
| AC04 | Historical gaps/future creation, no retroactive replacement | Not Run |
| AC05 | Open/finite boundary overlap rejected | Not Run |
| AC06 | Explicit ID/version/reason confirmation, eligible atomic replacement | Not Run |
| AC07 | Replacement failure rolls back predecessor | Not Run |
| AC08 | Upcoming edits and overlap/date safeguards | Not Run |
| AC09 | Started financial fields immutable, notes only | Not Run |
| AC10 | Active termination, reason, no backdate/extension | Not Run |
| AC11 | Upcoming hard delete only, no reopening | Not Run |
| AC12 | Employee referenced deletion blocked, FK and race | Not Run |
| AC13 | Employee/account/contract independence and inactive creation denied | Not Run |
| AC14 | Earliest hireDate including future, null and rehire | Not Run |
| AC15 | Derived status/timezone boundaries | Not Run |
| AC16 | Version conflict, actual/no-op increment behavior | Not Run |
| AC17 | All permissions including compound, fresh revocation | Not Run |
| AC18 | Scoped IDs, exact resources, no salary leakage | Not Run |
| AC19 | All filters/sorts/pagination, stable ties | Not Run |
| AC20 | Registry keys/values/auth/mixed denial | Not Run |
| AC21 | Actual concurrent independent MySQL connections | Not Run |
| AC22 | Named constraints and populated forward migration | Not Run |
| AC23 | Query plans, bounded reads, measured performance | Not Run |
| AC24 | Full regression, Pint, route cache, Composer and exact-head CI | Not Run |

No audit/control-compliance claim: actor/last editor and timestamps are not before/after history. Deployment, real migrations/grants/backups/restore not authorized. Review technical details in plan.md, tasks and pending decisions before implementation.
