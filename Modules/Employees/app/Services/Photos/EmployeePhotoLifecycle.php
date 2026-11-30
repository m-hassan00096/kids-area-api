<?php

namespace Modules\Employees\Services\Photos;

use App\Http\Middleware\RequestId;
use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use App\Support\SensitiveQueryScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Employees\Support\EmployeeInput;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

final readonly class EmployeePhotoLifecycle
{
    public function __construct(private EmployeePhotoStorage $storage, private ImageNormalizer $normalizer) {}

    public function stage(#[SensitiveParameter] UploadedFile $file): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Stage Employee photo before the transaction.');
        }
        try {
            $image = $this->normalizer->fromUpload($file);
        } catch (InvalidArgumentException) {
            EmployeeInput::invalid('photo');
        }

        return $this->storage->stage($image);
    }

    // The caller owns the candidate and captures the superseded key from the
    // locked Employee. Unknown outcomes retain both. Never sweep by age.
    public function finish(#[SensitiveParameter] ?string $candidate, #[SensitiveParameter] ?string $old, string $outcome): void
    {
        if (! in_array($outcome, ['committed', 'rolled_back', 'unknown'], true)) {
            throw new LogicException('Invalid Employee photo outcome.');
        }
        try {
            if ($outcome === 'unknown' || DB::transactionLevel() !== 0) {
                $this->warn('retained_uncertain');

                return;
            }
            $key = $outcome === 'committed' ? $old : $candidate;
            if ($key === null || ($outcome === 'committed' && $key === $candidate)) {
                return;
            }
            if (! ImageFormat::validKey($key)) {
                $this->warn('cleanup_failed');

                return;
            }
            if (SensitiveQueryScope::run(DB::connection(), fn () => Employee::query()->useWritePdo()->where('photo_path', $key)->exists())) {
                return;
            }
            $this->storage->delete($key);
        } catch (Throwable) {
            $this->warn('cleanup_failed');
        }
    }

    private function warn(string $outcome): void
    {
        try {
            Log::warning('Employee photo lifecycle retained file.', [
                'request_id' => app()->bound('request') ? RequestId::id(request()) : null,
                'outcome' => $outcome,
            ]);
        } catch (Throwable) {
            // A cleanup or diagnostic failure cannot reinterpret a commit.
        }
    }
}
