<?php

namespace Modules\People\Services\Photos;

use App\Http\Middleware\RequestId;
use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Modules\People\Models\Child;
use Modules\People\Support\FamilyInput;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

final readonly class ChildPhotoLifecycle
{
    public function __construct(private ChildPhotoStorage $storage) {}

    public function stage(#[SensitiveParameter] UploadedFile $file): string
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Stage child photos before opening the transaction.');
        }

        try {
            $image = (new ImageNormalizer)->fromUpload($file);
        } catch (InvalidArgumentException) {
            FamilyInput::invalid('photo');
        }

        return $this->storage->stage($image);
    }

    // Caller owns this attempt's candidate and captures old key under lock.
    // Unknown transaction outcome retains both; acknowledged commit stays committed.
    public function finish(?string $candidate, ?string $old, string $outcome): void
    {
        if (! in_array($outcome, ['committed', 'rolled_back', 'unknown'], true)) {
            throw new LogicException('Unknown child photo lifecycle outcome.');
        }
        try {
            if ($outcome === 'unknown' || DB::connection()->transactionLevel() !== 0) {
                $this->warn('retained_uncertain');

                return;
            }
        } catch (Throwable) {
            $this->warn('cleanup_failed');

            return;
        }
        $key = $outcome === 'committed' ? $old : $candidate;
        if ($key === null || ($outcome === 'committed' && $key === $candidate)) {
            return;
        }
        try {
            if (! ImageFormat::validKey($key)) {
                $this->warn('cleanup_failed');

                return;
            }
            if (Child::query()->useWritePdo()->where('photo_path', $key)->exists()) {
                return;
            }
            // Keys are immutable and never reused. No arbitrary/age-based sweep.
            $this->storage->delete($key);
        } catch (Throwable) {
            $this->warn('cleanup_failed');
        }
    }

    private function warn(string $outcome): void
    {
        try {
            Log::warning('Child photo lifecycle retained file.', [
                'request_id' => app()->bound('request') ? RequestId::id(request()) : null,
                'outcome' => $outcome,
            ]);
        } catch (Throwable) {
            // A diagnostic outage must not reinterpret a known commit.
        }
    }
}
