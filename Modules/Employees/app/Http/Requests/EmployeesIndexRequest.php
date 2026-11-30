<?php

namespace Modules\Employees\Http\Requests;

use App\Support\ApiResponse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Modules\Employees\Support\EmployeeInput;

abstract class EmployeesIndexRequest extends FormRequest
{
    private array $criteria = [];

    abstract protected function employees(): bool;

    public function authorize(): bool
    {
        $context = request()->attributes->get('staff_context');
        $key = $this->employees() ? 'employees.employees.index' : 'employees.jobs.index';

        return is_object(request()->attributes->get('staff_binding')) && is_array($context)
            && in_array($key, $context['permissions'] ?? [], true);
    }

    public function validationData(): array
    {
        return $this->query->all();
    }

    public function rules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $data = $validator->getData();
            $invalid = static fn (string $field) => $validator->errors()->add($field, ApiResponse::text('api.errors.validation'));
            if (array_diff(array_keys($data), ['filter', 'sort', 'page', 'perPage']) !== []
                || $this->getContent() !== '' || $this->files->count() !== 0) {
                $invalid('request');
            }
            $allowed = $this->employees() ? ['search', 'isActive', 'attendanceType', 'jobId'] : ['search', 'isActive'];
            $filter = array_key_exists('filter', $data) ? $data['filter'] : [];
            if (! is_array($filter) || array_diff(array_keys($filter), $allowed) !== []) {
                $invalid('filter');

                return;
            }
            $search = null;
            if (array_key_exists('search', $filter)) {
                $value = $filter['search'];
                if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || mb_strlen(Str::trim($value)) > 100) {
                    $invalid('filter.search');
                } else {
                    $search = Str::trim($value);
                }
            }
            $active = null;
            if (array_key_exists('isActive', $filter)) {
                $active = match ($filter['isActive']) {
                    '0' => 0,
                    '1' => 1,
                    default => null,
                };
                if ($active === null) {
                    $invalid('filter.isActive');
                }
            }
            $attendance = null;
            if (array_key_exists('attendanceType', $filter)) {
                $attendance = match ($filter['attendanceType']) {
                    '1' => 1,
                    '2' => 2,
                    default => null,
                };
                if ($attendance === null) {
                    $invalid('filter.attendanceType');
                }
            }
            $jobId = null;
            if (array_key_exists('jobId', $filter)) {
                $jobId = EmployeeInput::positiveToken($filter['jobId']);
                if ($jobId === null) {
                    $invalid('filter.jobId');
                }
            }
            $sort = array_key_exists('sort', $data) ? $data['sort'] : '-id';
            if (! in_array($sort, ['id', '-id', 'name', '-name'], true)) {
                $invalid('sort');
            }
            $page = array_key_exists('page', $data) ? $this->positiveInteger($data['page']) : 1;
            $perPage = array_key_exists('perPage', $data) ? $this->positiveInteger($data['perPage']) : 15;
            if ($page === null) {
                $invalid('page');
            }
            if ($perPage === null) {
                $invalid('perPage');
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $this->criteria = [
                'requested' => $filter, 'search' => $search, 'isActive' => $active,
                'attendanceType' => $attendance, 'jobId' => $jobId,
                'sort' => $sort, 'page' => $page, 'perPage' => min($perPage, 100),
            ];
        }];
    }

    public function criteria(): array
    {
        return $this->criteria;
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            return null;
        }

        return EmployeeInput::positiveToken(ltrim($value, '0'));
    }
}
