<?php

namespace Modules\People\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\People\Enums\ChildGender;
use Modules\People\Enums\ChildStatus;
use Modules\People\Enums\GuardianRelationship;

final class Child extends Model
{
    protected $table = 'children';

    protected $fillable = [
        'name',
        'gender',
        'birth_date',
        'relationship',
        'notes',
    ];

    protected $hidden = ['photo_path'];

    protected $attributes = ['is_active' => ChildStatus::ACTIVE->value];

    protected function casts(): array
    {
        return [
            'gender' => ChildGender::class,
            'birth_date' => 'immutable_date',
            'relationship' => GuardianRelationship::class,
            'is_active' => ChildStatus::class,
        ];
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }
}
