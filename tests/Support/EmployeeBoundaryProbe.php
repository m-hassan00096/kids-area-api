<?php

namespace Tests\Support;

use Illuminate\Http\JsonResponse;
use Modules\Employees\Http\Requests\CreateEmployeeAccountRequest;
use Modules\Employees\Http\Requests\EmployeeIndexRequest;
use Modules\Employees\Http\Requests\EmployeeMutationRequest;
use Modules\Employees\Http\Requests\EmployeesWriteRequest;
use Modules\Employees\Http\Requests\JobsIndexRequest;
use Modules\Employees\Http\Requests\StoreEmployeeRequest;
use Modules\Employees\Http\Requests\StoreJobRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeAccountRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeRequest;
use Modules\Employees\Http\Requests\UpdateJobRequest;

final class EmployeeBoundaryProbe
{
    public function storeJob(StoreJobRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function updateJob(UpdateJobRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function storeEmployee(StoreEmployeeRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function updateEmployee(UpdateEmployeeRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function createAccount(CreateEmployeeAccountRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function updateAccount(UpdateEmployeeAccountRequest $form): JsonResponse
    {
        return $this->fields($form);
    }

    public function jobs(JobsIndexRequest $form): JsonResponse
    {
        return response()->json($form->criteria());
    }

    public function employees(EmployeeIndexRequest $form): JsonResponse
    {
        return response()->json($form->criteria());
    }

    public function read(): JsonResponse
    {
        return response()->json(['id' => request()->attributes->get('employees_target_id')]);
    }

    private function fields(EmployeesWriteRequest $form): JsonResponse
    {
        $fields = $form->fields();
        $hasPassword = isset($fields['password']);
        unset($fields['password']);
        $photo = $form instanceof EmployeeMutationRequest ? $form->photo()?->getSize() : null;

        return response()->json(['fields' => $fields, 'id' => request()->attributes->get('employees_target_id'), 'hasPassword' => $hasPassword, 'photoBytes' => $photo]);
    }
}
