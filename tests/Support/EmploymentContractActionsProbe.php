<?php

namespace Tests\Support;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\Employees\Actions\CreateEmploymentContractAction;
use Modules\Employees\Actions\DeleteEmploymentContractAction;
use Modules\Employees\Actions\TerminateEmploymentContractAction;
use Modules\Employees\Actions\UpdateEmploymentContractAction;
use Modules\Employees\Http\Requests\DeleteEmploymentContractRequest;
use Modules\Employees\Http\Requests\EmploymentContractsIndexRequest;
use Modules\Employees\Http\Requests\StoreEmploymentContractRequest;
use Modules\Employees\Http\Requests\TerminateEmploymentContractRequest;
use Modules\Employees\Http\Requests\UpdateEmploymentContractRequest;
use Throwable;

final class EmploymentContractActionsProbe
{
    public function index(EmploymentContractsIndexRequest $form): JsonResponse
    {
        return ApiResponse::success($form->fields(), '');
    }

    public function show(): JsonResponse
    {
        // Transport only: the scoped read resource belongs to Phase F.
        return ApiResponse::success([], '');
    }

    public function store(StoreEmploymentContractRequest $form): JsonResponse
    {
        try {
            app(CreateEmploymentContractAction::class)->execute(request(), $form->fields());
        } catch (Throwable $failure) {
            // Test-only diagnostic: never return messages, SQL, arguments or
            // full paths, and never register this controller in production.
            request()->attributes->set('_test_contract_failure_site', basename($failure->getFile()).':'.$failure->getLine());

            throw $failure;
        }

        return ApiResponse::success([], __('employees.contract_created'), 201);
    }

    public function update(UpdateEmploymentContractRequest $form): JsonResponse
    {
        app(UpdateEmploymentContractAction::class)->execute(request(), $form->fields());

        return ApiResponse::success([], __('employees.contract_updated'));
    }

    public function terminate(TerminateEmploymentContractRequest $form): JsonResponse
    {
        app(TerminateEmploymentContractAction::class)->execute(request(), $form->fields());

        return ApiResponse::success([], __('employees.contract_terminated'));
    }

    public function destroy(DeleteEmploymentContractRequest $form): JsonResponse
    {
        app(DeleteEmploymentContractAction::class)->execute(request(), $form->fields());

        return ApiResponse::success([], __('employees.contract_deleted'));
    }
}
