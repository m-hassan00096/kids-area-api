<?php

namespace App\Services\Select;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Validation\ValidationException;
use LogicException;

final class SelectRegistry
{
    private array $providers = [];

    private array $readiness = [];

    public function register(string $key, SelectProvider $provider, ?Closure $beforeRead = null): void
    {
        if (isset($this->providers[$key])) {
            throw new LogicException('Duplicate registered Select provider.');
        }
        $this->providers[$key] = $provider;
        if ($beforeRead !== null) {
            $this->readiness[$key] = $beforeRead;
        }
    }

    public function resolve(mixed $requested, array $permissions): array
    {
        $keys = is_string($requested) ? explode(',', $requested) : [];
        if ($keys === [] || count($keys) > 5 || count(array_unique($keys)) !== count($keys)
            || array_diff($keys, array_keys($this->providers)) !== []) {
            throw ValidationException::withMessages(['selects' => ApiResponse::text('api.errors.validation')]);
        }

        // Complete authorization pass first. No provider reads on a mixed
        // unauthorized request, regardless of the order of requested keys.
        foreach ($keys as $key) {
            abort_unless($this->providers[$key]->allows($permissions), 403);
        }

        // A shared readiness callback runs once, only after authorization
        // of the complete requested batch, before any provider reads.
        $checked = [];
        foreach ($keys as $key) {
            $gate = $this->readiness[$key] ?? null;
            if ($gate !== null && ! isset($checked[spl_object_id($gate)])) {
                $gate();
                $checked[spl_object_id($gate)] = true;
            }
        }

        $data = [];
        foreach ($keys as $key) {
            $data[] = ['label' => $key, 'options' => $this->providers[$key]->options()];
        }

        return $data;
    }
}
