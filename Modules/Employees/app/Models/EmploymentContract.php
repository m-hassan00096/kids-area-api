<?php

namespace Modules\Employees\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Employees\Enums\CompensationType;
use Modules\Employees\Enums\ContractStatus;
use Modules\Identity\Models\User;

final class EmploymentContract extends Model
{
    protected $table = 'employment_contracts';

    protected $fillable = [
        'compensation_type',
        'monthly_salary',
        'class_rate',
        'start_date',
        'end_date',
        'notes',
    ];

    protected $hidden = [
        'employee_id',
        'monthly_salary',
        'class_rate',
        'notes',
        'termination_reason',
        'created_by_user_id',
        'updated_by_user_id',
        'employee',
        'creator',
        'editor',
    ];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return [
            'compensation_type' => CompensationType::class,
            'monthly_salary' => 'decimal:2',
            'class_rate' => 'decimal:2',
            'start_date' => 'immutable_date',
            'end_date' => 'immutable_date',
            'version' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function statusOn(string $today): ContractStatus
    {
        return ContractStatus::forDates($this->start_date->toDateString(), $this->end_date?->toDateString(), $today);
    }
}
