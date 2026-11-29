<?php

namespace Modules\Identity\Services\Avatar;

use App\Services\Images\ImageNormalizer;
use App\Support\ApiResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AvatarImageNormalizer
{
    public function fromUpload(#[SensitiveParameter] UploadedFile $file): NormalizedAvatar
    {
        try {
            $image = (new ImageNormalizer)->fromUpload($file);
        } catch (InvalidArgumentException) {
            $this->invalid();
        }

        return new NormalizedAvatar($image->extension, $image->bytes);
    }

    public function normalize(#[SensitiveParameter] string $bytes, string $extension): NormalizedAvatar
    {
        try {
            $image = (new ImageNormalizer)->normalize($bytes, $extension);
        } catch (InvalidArgumentException) {
            $this->invalid();
        }

        return new NormalizedAvatar($image->extension, $image->bytes);
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['avatar' => ApiResponse::text('api.errors.validation')]);
    }
}
