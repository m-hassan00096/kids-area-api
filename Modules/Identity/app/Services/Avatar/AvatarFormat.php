<?php

namespace Modules\Identity\Services\Avatar;

use App\Services\Images\ImageFormat;

final class AvatarFormat
{
    public const LIMIT = ImageFormat::LIMIT;

    public static function extension(string $name): ?string
    {
        return ImageFormat::extension($name);
    }

    public static function mime(string $extension): ?string
    {
        return ImageFormat::mime($extension);
    }

    public static function validKey(string $key): bool
    {
        return ImageFormat::validKey($key);
    }

    public static function structure(string $bytes, string $extension): bool
    {
        return ImageFormat::structure($bytes, $extension);
    }

    public static function normalized(string $bytes, string $extension): bool
    {
        return ImageFormat::normalized($bytes, $extension);
    }
}
