<?php

namespace App\Services\Images;

use SensitiveParameter;

final readonly class NormalizedImage
{
    public function __construct(public string $extension, #[SensitiveParameter] public string $bytes) {}
}
