<?php

namespace Modules\People\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;
use Modules\People\Support\FamilyInput;
use SensitiveParameter;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class NormalizeChildrenInput
{
    public function handle(#[SensitiveParameter] Request $request, Closure $next): Response
    {
        $method = $request->getMethod();
        $path = $request->getPathInfo();
        $real = $request->getRealMethod();
        $mediaType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        $childCreate = $method === 'POST' && $path === '/api/v1/children';
        $childUpdate = $method === 'PUT' && preg_match('#\A/api/v1/children/[1-9][0-9]*\z#D', $path) === 1;
        $multipart = $mediaType === 'multipart/form-data' && $real === 'POST';
        $override = $multipart && $childUpdate && ($request->request->all()['_method'] ?? null) === 'PUT';
        if ($real !== $method && ! $override) {
            FamilyInput::invalid('request');
        }

        $files = $request->files->all();
        if (in_array($method, ['GET', 'HEAD', 'DELETE'], true)) {
            $index = in_array($method, ['GET', 'HEAD'], true) && $path === '/api/v1/children';
            if ((! $index && $request->query->count() !== 0) || $request->getContent() !== ''
                || $request->request->count() !== 0 || $files !== []) {
                FamilyInput::invalid('request');
            }
            if ($index) {
                $filter = $request->query->all()['filter'] ?? null;
                if (is_array($filter) && is_string($filter['search'] ?? null)) {
                    $filter['search'] = Str::trim($filter['search']);
                    $request->query->set('filter', $filter);
                }
            }

            return $next($request);
        }

        if ($request->query->count() !== 0) {
            FamilyInput::invalid('request');
        }
        if ($request->isJson()) {
            if ($files !== []) {
                FamilyInput::invalid('photo');
            }
            try {
                $body = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                abort(400);
            }
            if (! $body instanceof stdClass) {
                FamilyInput::invalid('request');
            }
            $data = get_object_vars($body);
            if (array_key_exists('guardian', $data)) {
                if (! $data['guardian'] instanceof stdClass) {
                    FamilyInput::invalid('guardian');
                }
                $data['guardian'] = get_object_vars($data['guardian']);
            }
        } elseif ($multipart && ($childCreate || $override)) {
            $data = $request->request->all();
            if ($override) {
                unset($data['_method']);
            }
            // Symfony may omit UPLOAD_ERR_NO_FILE; inspect native parsed metadata.
            if ($_FILES !== []) {
                $native = $_FILES['photo'] ?? null;
                if (array_keys($_FILES) !== ['photo'] || ! is_array($native)
                    || ! is_string($native['name'] ?? null) || ($native['error'] ?? null) !== UPLOAD_ERR_OK) {
                    FamilyInput::invalid('photo');
                }
            }
            if (array_key_exists('photo', $data)) {
                FamilyInput::invalid('photo');
            }
            if ($files !== []) {
                $file = $files['photo'] ?? null;
                if (array_keys($files) !== ['photo'] || ! $file instanceof UploadedFile || ! $file->isValid()
                    || $file->getSize() === false || $file->getSize() < 1 || $file->getSize() > 2097152) {
                    FamilyInput::invalid('photo');
                }
            }
            foreach (['gender', 'relationship', 'guardianId'] as $field) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }
                if ($field === 'relationship' && $data[$field] === '') {
                    $data[$field] = null;

                    continue;
                }
                $data[$field] = FamilyInput::positiveToken($data[$field]) ?? FamilyInput::invalid($field);
            }
            if (($data['birthDate'] ?? null) === '') {
                $data['birthDate'] = null;
            }
            if (array_key_exists('removePhoto', $data)) {
                $data['removePhoto'] = match ($data['removePhoto']) {
                    '1', 'true' => true,
                    '0', 'false' => false,
                    default => FamilyInput::invalid('removePhoto'),
                };
            }
            if (($data['removePhoto'] ?? false) && $files !== []) {
                FamilyInput::invalid('photo');
            }
        } else {
            FamilyInput::invalid('request');
        }

        $request->attributes->set('family_input', $data);
        $request->attributes->set('family_today', now('Africa/Cairo')->toDateString());

        return $next($request);
    }
}
