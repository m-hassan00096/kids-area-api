<?php

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\Job;
use Modules\Employees\Services\Photos\EmployeePhotoStorage;

final class EmployeeListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $employee = $this->resource;
        if (! $employee instanceof Employee || ! $employee->relationLoaded('job') || ! $employee->getRelation('job') instanceof Job) {
            throw new LogicException('Missing projected Employee job.');
        }
        $job = $employee->getRelation('job');

        return [
            'id' => (int) $employee->id,
            'name' => $employee->name,
            'phone' => $employee->phone,
            'job' => ['id' => (int) $job->id, 'name' => $job->name],
            'attendanceType' => $employee->attendance_type->value,
            'photo' => app(EmployeePhotoStorage::class)->url($employee->photo_path),
            'isActive' => $employee->is_active->value,
        ];
    }
}
