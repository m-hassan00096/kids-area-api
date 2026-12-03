<?php

namespace Modules\Employees\Services;

use App\Exceptions\BusinessException;
use App\Http\Middleware\RequestId;
use App\Support\ApiResponse;
use App\Support\SensitiveQueryScope;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Modules\Activities\Services\TrainerAssignmentGuard;
use Modules\Employees\Enums\JobStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\Job;
use Modules\Employees\Support\ContractInput;
use Modules\Employees\Support\EmployeeInput;
use Modules\Identity\Models\User;
use Modules\Identity\Services\CurrentStaffMutation;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Services\EmploymentContractsActivation;
use Modules\Identity\Services\IdentityAccess;
use Modules\Identity\Services\IdentityAccessMutation;
use Modules\Identity\Services\IdentityMutex;
use Modules\Identity\Services\StaffSession;
use PDOException;
use SensitiveParameter;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

final readonly class EmployeeMutation
{
    private const CAPABILITIES = [
        'job.store' => ['employees.jobs.store'],
        'job.update' => ['employees.jobs.update'],
        'job.delete' => ['employees.jobs.delete'],
        'employee.store' => ['employees.employees.store'],
        'employee.update' => ['employees.employees.update'],
        'employee.delete' => ['employees.employees.delete'],
        'account.store' => ['employees.employees.show', 'identity.users.create'],
        'account.update' => ['employees.employees.show', 'identity.users.update'],
        'contract.store' => ['employees.employees.show', 'employees.contracts.store'],
        'contract.replace' => ['employees.employees.show', 'employees.contracts.store', 'employees.contracts.terminate'],
        'contract.update' => ['employees.employees.show', 'employees.contracts.update'],
        'contract.terminate' => ['employees.employees.show', 'employees.contracts.terminate'],
        'contract.delete' => ['employees.employees.show', 'employees.contracts.delete'],
    ];

    public function __construct(
        private IdentityMutex $mutex,
        private CurrentStaffMutation $currentStaff,
        private IdentityAccess $access,
        private IdentityAccessMutation $identity,
        private EmployeesActivation $activation,
        private EmployeeConstraintErrors $constraints,
        private StaffSession $sessions,
        private EmploymentContractsActivation $contractsActivation,
        private ContractOverlapChecker $contracts,
        private TrainerAssignmentGuard $trainerAssignments,
    ) {}

    public function assertAdmitted(#[SensitiveParameter] Request $request, string $operation): void
    {
        $required = self::CAPABILITIES[$operation] ?? throw new LogicException('Unsupported Employees mutation.');
        $context = $request->attributes->get('staff_context');
        abort_unless($request === request() && is_object($request->attributes->get('staff_binding'))
            && is_array($context) && array_diff($required, $context['permissions'] ?? []) === [], 403);
    }

    public function execute(
        #[SensitiveParameter] Request $request,
        string $operation,
        ?int $requestedJobId,
        #[SensitiveParameter] Closure $mutation,
        EmployeeMutationOutcome $outcome,
        #[SensitiveParameter] ?array $contractRange = null,
    ): mixed {
        $this->assertAdmitted($request, $operation);
        $this->mutex->ensureOuterTransactionAvailable();
        $required = self::CAPABILITIES[$operation];
        $targetId = $request->attributes->get('employees_target_id');
        if (! in_array($operation, ['job.store', 'employee.store'], true)) {
            abort_unless(is_int($targetId) && $targetId > 0, 404);
        } else {
            $targetId = null;
        }
        if (in_array($operation, ['employee.store', 'employee.update'], true)) {
            if ($requestedJobId === null || $requestedJobId < 1) {
                EmployeeInput::invalid('jobId');
            }
        } elseif ($requestedJobId !== null) {
            throw new LogicException('Unexpected requested Job.');
        }

        $contractOperation = str_starts_with($operation, 'contract.');
        $contractId = null;
        if ($contractOperation && ! in_array($operation, ['contract.store', 'contract.replace'], true)) {
            $contractId = $request->attributes->get('employees_contract_id');
            abort_unless(is_int($contractId) && $contractId > 0, 404);
        }
        if ($contractRange !== null) {
            if (! in_array($operation, ['contract.store', 'contract.replace', 'contract.update'], true)
                || array_keys($contractRange) !== ['startDate', 'endDate']) {
                throw new LogicException('Invalid contract mutation range.');
            }
            ContractInput::date($contractRange['startDate'], 'startDate');
            if ($contractRange['endDate'] !== null && ContractInput::date($contractRange['endDate'], 'endDate') < $contractRange['startDate']) {
                EmployeeInput::invalid('endDate');
            }
        } elseif (in_array($operation, ['contract.store', 'contract.replace'], true)) {
            throw new LogicException('Missing contract creation range.');
        }

        $connection = DB::connection();
        $pdo = null;
        $wait = null;
        $commitAttempted = false;
        $failure = null;
        $outcome->state = 'rolled_back';
        $outcome->retainFiles = false;
        $outcome->selfRevoked = false;
        $request->attributes->set('employees_outcome', 'rolled_back');

        try {
            $pdo = $connection->getPdo();
            $wait = (int) $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value', [], false)->value;
            $connection->statement('SET SESSION innodb_lock_wait_timeout = 5');
            $outcome->state = 'unknown';
            $result = SensitiveQueryScope::run($connection, function () use ($connection, $request, $required, $operation, $targetId, $requestedJobId, $mutation, $outcome, $contractOperation, $contractId, $contractRange, &$commitAttempted): mixed {
                return $connection->transaction(function () use ($request, $required, $operation, $targetId, $requestedJobId, $mutation, $outcome, $contractOperation, $contractId, $contractRange, &$commitAttempted): mixed {
                    $manager = $this->mutex->lock();
                    [$actor, $prepared] = $this->currentStaff->lockPrepared($request, $required, function () use ($request, $operation, $targetId, $contractOperation): array {
                        $this->activation->requireCompleted();
                        if ($contractOperation) {
                            $this->contractsActivation->requireCompleted();
                        }
                        $contractSchema = $operation === 'employee.delete' && $this->contractsActivation->schemaForEmployeeDeletion();
                        $snapshot = null;
                        $linked = null;
                        if ($targetId !== null && ! str_starts_with($operation, 'job.')) {
                            // Cooperating writers already serialize on the Manager.
                            // This discovery is not the authoritative domain lock.
                            $snapshot = DB::table('employees')->useWritePdo()->where('id', $targetId)->first(['id', 'job_id', 'user_id']);
                            abort_if($snapshot === null, 404);
                            if ($snapshot->user_id !== null) {
                                abort_if((int) $snapshot->user_id <= 1, 404);
                                $linked = User::query()->whereKey($snapshot->user_id)->lockForUpdate()->first();
                                abort_unless($linked instanceof User, 404);
                            }
                        }
                        $mayUpdate = $this->access->currentHasAll(['identity.users.update'], (int) $request->attributes->get('staff_binding')->auth_user_id);

                        return [$snapshot, $linked, $mayUpdate, $contractSchema];
                    }, employeeAuthority: true);
                    [$snapshot, $linked, $mayUpdate, $contractSchema] = $prepared;

                    $jobIds = array_values(array_unique(array_filter([
                        $requestedJobId,
                        $snapshot === null ? null : (int) $snapshot->job_id,
                        str_starts_with($operation, 'job.') ? $targetId : null,
                    ], static fn ($id) => $id !== null)));
                    sort($jobIds, SORT_NUMERIC);
                    $jobs = Job::query()->whereIn('id', $jobIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    if (str_starts_with($operation, 'job.') && $targetId !== null) {
                        abort_unless($jobs->has($targetId), 404);
                    }
                    if ($requestedJobId !== null && ($jobs->get($requestedJobId)?->is_active !== JobStatus::ACTIVE)) {
                        EmployeeInput::invalid('jobId');
                    }

                    // Lock linked rows used by the shared viability postcondition
                    // together with the write target and existing job references.
                    // No new pre-existing access rows are acquired after session.
                    $rows = Employee::query()->where(function ($query) use ($snapshot, $operation, $targetId): void {
                        $query->whereNotNull('user_id');
                        if ($snapshot !== null) {
                            $query->orWhere('id', $snapshot->id);
                        }
                        if ($targetId !== null && str_starts_with($operation, 'job.')) {
                            $query->orWhere('job_id', $targetId);
                        }
                    })->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    $employee = $snapshot === null ? null : $rows->get($snapshot->id);
                    if ($snapshot !== null) {
                        abort_unless($employee instanceof Employee, 404);
                        if ((int) $employee->job_id !== (int) $snapshot->job_id
                            || ($employee->user_id === null ? null : (int) $employee->user_id) !== ($snapshot->user_id === null ? null : (int) $snapshot->user_id)) {
                            throw new BusinessException(__('employees.state_changed'), 409, 'EMPLOYEE_STATE_CHANGED');
                        }
                    }

                    $contractScope = $contractOperation
                        ? $this->contracts->lockScope((int) $employee->id, $contractId, $contractRange)
                        : null;
                    // Only mutations capable of reducing coverage need a
                    // before/after comparison. Pure notes/pay edits and
                    // non-replacing contract creation cannot remove dates.
                    $coverageMayChange = in_array($operation, ['contract.replace', 'contract.terminate', 'contract.delete'], true)
                        || ($operation === 'contract.update' && $contractRange !== null && $contractScope?->target !== null
                            && ($contractScope->target->start_date->toDateString() !== $contractRange['startDate']
                                || $contractScope->target->end_date?->toDateString() !== $contractRange['endDate']));
                    $coverage = $coverageMayChange && $employee !== null
                        ? $this->trainerAssignments->captureCoverageLocked((int) $employee->id)
                        : null;
                    $result = $mutation(new EmployeeMutationContext($operation, $actor, $jobs, $employee, $linked, $mayUpdate, $outcome, $contractScope, $contractSchema));
                    if ($coverage !== null) {
                        $this->trainerAssignments->assertCoverageRetainedLocked((int) $employee->id, $coverage);
                    }
                    $this->identity->assertPostcondition((int) $manager->id);
                    $commitAttempted = true;

                    return $result;
                }, 1);
            });
            $outcome->state = 'committed';
        } catch (Throwable $exception) {
            $failure = $exception;
            if ($outcome->state === 'unknown' && ! $commitAttempted && ! $this->connectionFailure($exception)) {
                try {
                    if ($connection->transactionLevel() === 0 && $connection->getRawPdo() === $pdo
                        && $pdo !== null && ! $pdo->inTransaction()) {
                        $outcome->state = 'rolled_back';
                    }
                } catch (Throwable) {
                    // Unknown outcomes are never replayed.
                }
            }
        } finally {
            try {
                if ($outcome->state === 'unknown' || ($pdo !== null && $connection->getRawPdo() !== $pdo)) {
                    $connection->disconnect();
                } elseif ($wait !== null) {
                    $connection->statement('SET SESSION innodb_lock_wait_timeout = '.$wait);
                }
            } catch (Throwable $restoreFailure) {
                $connection->disconnect();
                $outcome->retainFiles = true;
                $this->warn($request, 'Employees lock timeout restoration failed.', $restoreFailure);
                if ($failure === null && $outcome->state !== 'committed') {
                    $failure = $restoreFailure;
                }
            }
            try {
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            } catch (Throwable $cacheFailure) {
                $outcome->retainFiles = true;
                $this->warn($request, 'Employees permission cache invalidation failed.', $cacheFailure);
                if ($failure === null && $outcome->state !== 'committed') {
                    $failure = $cacheFailure;
                }
            }
        }

        $request->attributes->set('employees_outcome', $outcome->state);
        if ($failure !== null) {
            if ($failure instanceof AuthenticationException && $outcome->state === 'rolled_back') {
                try {
                    $this->currentStaff->retireInvalid($request);
                } catch (Throwable $retireFailure) {
                    $this->warn($request, 'Invalid Employees session retirement failed.', $retireFailure);
                }
            }
            if ($outcome->state === 'unknown' || $this->connectionFailure($failure)
                || ($failure instanceof PDOException && in_array((int) ($failure->errorInfo[1] ?? 0), [1205, 1213], true))) {
                throw new BusinessException(ApiResponse::text('api.errors.unavailable'), 503);
            }
            if ($outcome->state === 'rolled_back' && $failure instanceof QueryException) {
                throw $this->constraints->translate($failure);
            }

            throw $failure;
        }
        if ($outcome->state === 'committed' && $outcome->selfRevoked) {
            $this->sessions->clearRevokedBrowser($request);
        }

        return $result;
    }

    private function connectionFailure(#[SensitiveParameter] Throwable $failure): bool
    {
        return $failure instanceof PDOException && in_array((int) ($failure->errorInfo[1] ?? 0), [2002, 2003, 2006, 2013], true);
    }

    private function warn(#[SensitiveParameter] Request $request, string $message, #[SensitiveParameter] Throwable $failure): void
    {
        try {
            Log::warning($message, ['request_id' => RequestId::id($request), 'exception_class' => $failure::class]);
        } catch (Throwable) {
            // Diagnostics cannot change an acknowledged outcome.
        }
    }
}
