<?php

namespace Modules\People\Services\Photos;

use App\Services\Images\NormalizedImage;
use Modules\People\Models\Child;
use RuntimeException;

final readonly class ReadChildPhoto
{
    public function __construct(private ChildPhotoStorage $storage) {}

    public function execute(int $id): NormalizedImage
    {
        $target = Child::query()->useWritePdo()->whereKey($id)->first(['id', 'photo_path']);
        abort_if($target === null || $target->photo_path === null, 404);
        $key = $target->photo_path;
        try {
            return $this->storage->read($key);
        } catch (RuntimeException $exception) {
            $current = Child::query()->useWritePdo()->whereKey($id)->first(['id', 'photo_path']);
            abort_if($current === null || $current->photo_path === null, 404);
            if ($current->photo_path === $key) {
                throw $exception;
            }

            return $this->storage->read($current->photo_path);
        }
    }
}
