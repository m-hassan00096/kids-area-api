<?php

namespace Modules\People\Services\Families;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use SensitiveParameter;

final class FamilyConstraintErrors
{
    // Only a proven rollback can reach this mapper from FamilyMutation.
    public function translate(#[SensitiveParameter] QueryException $exception): QueryException|BusinessException
    {
        if ($exception->getConnectionName() !== config('database.default')
            || ($exception->errorInfo[0] ?? null) !== '23000'
            || (int) ($exception->errorInfo[1] ?? 0) !== 1062
            || preg_match('/\A(?:insert\s+into|update)\s+\x60?(guardians|children)\x60?\s/i', strtolower(ltrim($exception->getSql())), $table) !== 1
            || preg_match("/ for key '([^']+)'\\z/", (string) ($exception->errorInfo[2] ?? ''), $key) !== 1) {
            return $exception;
        }

        if ($table[1] === 'guardians' && in_array($key[1], ['uq_guardians_phone', 'guardians.uq_guardians_phone'], true)) {
            return new BusinessException(ApiResponse::text('people.guardians.phone_duplicate'), 409, 'GUARDIAN_PHONE_ALREADY_EXISTS');
        }
        if ($table[1] === 'children' && in_array($key[1], ['uq_children_guardian_name', 'children.uq_children_guardian_name'], true)) {
            return new BusinessException(ApiResponse::text('people.children.name_duplicate'), 409, 'CHILD_NAME_ALREADY_EXISTS');
        }

        return $exception;
    }
}
