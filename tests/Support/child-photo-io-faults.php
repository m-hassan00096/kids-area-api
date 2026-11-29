<?php

namespace Modules\People\Services\Photos;

// Only the guarded native HTTP fixture loads these functions for the
// synthetic partial-write/close failure modes. No production override.
function fwrite($handle, #[\SensitiveParameter] string $data): int|false
{
    if (request()->headers->get('X-Identity-Test-Mode') === 'family-action-photo-write-failure') {
        \fwrite($handle, substr($data, 0, 1));

        return false;
    }

    return \fwrite($handle, $data);
}

function fclose($handle): bool
{
    $closed = \fclose($handle);
    if (request()->headers->get('X-Identity-Test-Mode') === 'family-action-photo-close-failure') {
        return false;
    }

    return $closed;
}
