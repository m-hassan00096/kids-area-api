# Employees F02 — Technical Plan

> Written draft for review; no implementation or test evidence. Baseline develop 41876814d26cf59f1e26698db98ed8fc0c96afc7 (F01 PR #23, CI 46419777790, five jobs successful, 482 tests/58,243 assertions). Expected inventory 15→16 migrations, 46→52 routes, 37→43 permissions, 15→17 selects, nine essentials unchanged. Verify actual counts.
> Sources: [spec](spec.md), [F01 plan](../employees-core/plan.md), [Employees](../../../docs/03-modules/employees.md), project standards.

## TP01–02 Schema and module
Laravel12/PHP8.2, MySQL8 InnoDB, existing Employees nwidart module, no packages or new module. Single forward migration following 000015, candidate 000016_create_employment_contracts_table.php. Actual date/name verified against inventory. One CREATE, no grant writes; historical migrations unchanged. Candidate exact DDL:
```sql
CREATE TABLE employment_contracts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 employee_id BIGINT UNSIGNED NOT NULL,
 compensation_type TINYINT UNSIGNED NOT NULL,
 monthly_salary DECIMAL(12,2) NULL,
 class_rate DECIMAL(12,2) NULL,
 start_date DATE NOT NULL,
 end_date DATE NULL,
 notes TEXT NULL,
 termination_reason TEXT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 updated_by_user_id BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL,
 updated_at TIMESTAMP NOT NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_contracts_employee_start (employee_id,start_date),
 KEY ix_contracts_created_by (created_by_user_id),
 KEY ix_contracts_updated_by (updated_by_user_id),
 CONSTRAINT fk_contracts_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_contracts_created_by FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_contracts_updated_by FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT chk_contracts_type CHECK (compensation_type IN (1,2,3)),
 CONSTRAINT chk_contracts_dates CHECK (end_date IS NULL OR end_date >= start_date),
 CONSTRAINT chk_contracts_compensation CHECK (
  (compensation_type=1 AND monthly_salary IS NOT NULL AND monthly_salary>0 AND class_rate IS NULL)
  OR (compensation_type=2 AND monthly_salary IS NULL AND class_rate IS NOT NULL AND class_rate>0)
  OR (compensation_type=3 AND monthly_salary IS NOT NULL AND monthly_salary>0 AND class_rate IS NOT NULL AND class_rate>0)
 ),
 CONSTRAINT chk_contracts_version CHECK (version>0)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```
Preflight actual engine/strict SQL/UTC, exact parent types, CHECK enforcement, DATE range and timestamp conventions; no silent constraint removal. Exact decimal string input (positive, max 10 integral and 2 fractional digits; canonical two-decimal output), no floats or automatic rounding of excess precision. Candidate text max 2000 characters for notes/reason; normalize nullable optional notes, required trimmed nonblank reason; validate UTF-8 and reject arrays. Text limits are proposed review details, not independently approved. Actor columns track creation/last editor only, not audit. RESTRICT user references must be checked against existing Identity behavior; no unrelated account deletion policy changes. No stored status/hire_date, soft delete, money ledger or downstream placeholders.

## TP03 File structure / actions
Under Modules/Employees/app: Models/EmploymentContract; Enums/CompensationType, ContractStatus (integer, localized; status computed); Actions/CreateEmploymentContractAction, UpdateEmploymentContractAction, DeleteEmploymentContractAction, TerminateEmploymentContractAction; Http/Controllers/EmploymentContractsController; Http/Requests/EmploymentContractsIndexRequest, StoreEmploymentContractRequest, UpdateEmploymentContractRequest, DeleteEmploymentContractRequest, TerminateEmploymentContractRequest; Http/Resources/EmploymentContractListResource and EmploymentContractResource; Queries/EmploymentContractsQuery; focused Services/ContractOverlapChecker if needed; Services/Select/CompensationTypeOptionsProvider, ContractStatusOptionsProvider. Modify existing Employee, EmployeeResource, EmployeesQuery (detail only), DeleteEmployeeAction, EmployeeMutation, EmployeeConstraintErrors, EmployeesPermissions, EmployeesServiceProvider, routes/api.php, lang/ar/employees.php, owning Identity catalogue/seed/provision/bootstrap/activation as required. Reuse existing middleware and exception boundary; no repository or generic service layer. Exact names subject to inspection.

## TP04 Transaction and concurrency
Reuse actual EmployeeMutation outer transaction and existing IdentityMutex, CurrentStaffMutation::lockPrepared, IdentityAccessMutation postcondition, SensitiveQueryScope, EmployeeMutationOutcome. Preserve ordering: permanent Manager row → current access/role/user/pivot authority and affected canonical User locks → initiating session → Job IDs ascending → Employee rows ascending (including linked rows required for viability) → relevant contract rows ordered by ID → DML → existing postcondition → commit. No new reverse access locks, no second outer/nested independent commit. Conditional terminate permission must be included in required fresh capability set when confirmation supplied, before target mutation; do not rely on stale cache. Scope employee/contract lookup after permissions; verify employee eligibility/current contract state under lock. Every cooperating contract writer holds employee row lock; delete employee checks indexed references under same boundary and real FK; no orphan or cascade/photo deletion on rejected employee delete.

Overlap authoritative locking/current read on primary after employee lock: employee_id = target AND (new_end IS NULL OR start_date <= new_end) AND (end_date IS NULL OR end_date >= new_start), exclude target ID for update. No overlap reliance solely on unique constraint or pre-admission validation. Lock only relevant scoped rows in consistent order; capture business today once after locks; use configured IANA timezone and date-only arithmetic. Check all overlaps, allow only one currently active open predecessor with strict later start and replacement date >= today, matching explicit id/version/reason; no finite/future predecessor, stale/irrelevant confirmation or silent retarget. Old end = new start minus one day, set reason/last actor and increment version, create new version1; both atomic. No direct retroactive termination; same-day replacement exception documented. Delete upcoming does not restore old term. Version compares on all edits/deletes/termination/closure, increment only actual changes; no-op still checks version. No idempotency store, no blind retry; 5s wait, one attempt, restore session settings, same PDO identity, known commit/rollback/unknown outcomes, safe 503/500 using existing mapping. Do not reinterpret acknowledged commit due to subsequent cache cleanup. Named expected constraints only mapped to safe 409/422; unexpected errors safe. Protect sensitive SQL/bindings/request bodies including error paths.

## TP05–06 Indexes and reads
Unique(employee_id,start_date) supports chronological reads, hireDate MIN and overlap. Candidate (employee_id,end_date) only if actual EXPLAIN/ANALYZE supports it; actor FK indexes required. No speculative per-enum/version index. Spatie Query Builder exact filters/sorts in spec, stable default start_date DESC,id DESC; status predicates use same captured business date as Resource, never persist status. Paginated explicit columns and consistent primary snapshot; detail scoped by both IDs. Employee list remains unchanged/no new contract query per row; detail obtains indexed MIN without exposing other contract fields. Measure actual query count and memory, no cache. Resource canonical money strings, no raw Eloquent serialization.

## TP07–08 Permission and Select activation
Six new keys in EmployeesPermissions, central PermissionCatalogue, no changes to existing nine essentials. Initial Manager-only additive grants via existing Identity-owned one-time marker pattern, candidate employees.contracts.v1 and identity:provision-employment-contracts-catalogue --confirm-reviewed-upgrade. Require F01 completed marker, correct new schema and existing prerequisites; preserve existing grants/aliases/roles and viable admin; no auto regrant on repeat/seed, atomic marker/grants and safe failure, fresh bootstrap reviewed. Fail closed F02 routes/providers before activation; F01 existing behavior must not regress (including employee detail and deletion in preactivation state; verify exact schema/activation order, no unsafe mixed writers). No new essential capability. All nested routes require employee show plus specific permission; conditional close adds terminate. Two static enum providers use spec allowlists, authorized complete batch before reads, no contract table reads; reuse registry. Preserve middleware and route cache, no multipart override for contracts. Extend precise no-store select keys as needed. Existing ProtectSensitiveQueries already covers api/v1/employees/*; verify real protection, no raw pay/notes in logs or session flash.

## TP09–12 Verification and delivery
Guarded existing CI MySQL fixture only, verify env/connection/database/account/engine before destructive test setup (APP_ENV=testing, GITHUB_ACTIONS=true, DB_URL empty, 127.0.0.1:3306, kids_area_test, kids_area_ci, exact configured socket/connection); no live data. Candidate DDL preflight before migration; direct invalid inserts, FK, null combination and decimal/date tests, populated exact 15-migration baseline with unchanged existing data/grants/markers/session/photo references and synthetic bytes; repeat migrate no-op. Real independent HTTP/MySQL race tests: overlap, renewal, stale edit, edit/delete, edit/terminate, employee delete/stop vs create, permission/session revocation and timeout. Actual fault injection between closure and creation, known rollback, unknown acknowledgement, no false rollback, safe diagnostics. Validate all six endpoints, scoped IDs, exact resource fields, no salary elsewhere, authorization matrix, filters and Select mixed denial. Suggested suites EmploymentContract{Schema,Input,Actions,ApiHttp,AuthorizationHttp,RaceHttp,FaultHttp,Version,Provisioning,ForwardMigration,Performance}Test. Keep existing security regressions. Synthetic scales 200/500/2000/10000 employees averaging 5 nonoverlapping contracts, measure indexed queries, list/detail, memory, writes/lock wait; manager mutex serializes sensitive writes, no claimed SLA. EXPLAIN/EXPLAIN ANALYZE actual MySQL, compare F01 list query counts; justify additional index only from evidence. Run full PHPUnit, Pint, route cache, Composer validation/audit and exact-head required CI. Record actual counts/outcomes. All 24 ACs Not Run. No production migrations/grants, deployment, backup/restore, audit, historical correction, payroll or new packages. Retain F01 release gates (legacy accounts, host photo security, coherent daily backup/isolated restore). Explicit docs merge, separate implementation approval, separate final merge to develop. PR #24 remains untouched pending explicit resolution; single living handoff update after resolving it, before docs merge.
