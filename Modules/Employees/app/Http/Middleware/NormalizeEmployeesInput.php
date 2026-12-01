<?php

namespace Modules\Employees\Http\Middleware;

use App\Services\Images\ImageFormat;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;
use Modules\Employees\Support\EmployeeInput;
use SensitiveParameter;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class NormalizeEmployeesInput
{
    public function handle(#[SensitiveParameter] Request $request, Closure $next): Response
    {
        $method = $request->getMethod();
        $real = $request->getRealMethod();
        $path = $request->getPathInfo();
        $employee = preg_match('#\A/api/v1/employees/([1-9][0-9]*)\z#D', $path, $match) === 1
            && EmployeeInput::positiveToken($match[1]) !== null;
        $contracts = preg_match('#\A/api/v1/employees/([1-9][0-9]*)/contracts(?:/([1-9][0-9]*)(/terminate)?)?\z#D', $path, $contractMatch) === 1
            && EmployeeInput::positiveToken($contractMatch[1]) !== null
            && (! isset($contractMatch[2]) || EmployeeInput::positiveToken($contractMatch[2]) !== null);
        $contractCollection = $contracts && ! isset($contractMatch[2]);
        $contractDelete = $contracts && isset($contractMatch[2]) && ! isset($contractMatch[3]) && $method === 'DELETE';
        if ($contracts && ($real !== $method || $request->headers->has('X-HTTP-Method-Override'))) {
            EmployeeInput::invalid('request');
        }
        $create = $method === 'POST' && $path === '/api/v1/employees';
        $update = $method === 'PUT' && $employee;
        $mediaType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        $multipart = $mediaType === 'multipart/form-data' && $real === 'POST';
        $override = $multipart && $update && ($request->request->all()['_method'] ?? null) === 'PUT';
        if ($real !== $method && ! $override) {
            EmployeeInput::invalid('request');
        }

        $files = $request->files->all();
        if (in_array($method, ['GET', 'HEAD', 'DELETE'], true)) {
            $index = in_array($method, ['GET', 'HEAD'], true) && ($contractCollection || in_array($path, ['/api/v1/jobs', '/api/v1/employees'], true));
            if ((! $index && ! $contractDelete && $request->query->count() !== 0) || $request->getContent() !== ''
                || $request->request->count() !== 0 || $files !== []) {
                EmployeeInput::invalid('request');
            }
            if ($contractDelete) {
                $request->attributes->set('employees_input', $request->query->all());
            }
            if ($index && ! $contracts) {
                $filter = $request->query->all()['filter'] ?? null;
                if (is_array($filter) && is_string($filter['search'] ?? null) && mb_check_encoding($filter['search'], 'UTF-8')) {
                    $filter['search'] = Str::trim($filter['search']);
                    $request->query->set('filter', $filter);
                }
            }

            return $next($request);
        }

        if ($request->query->count() !== 0) {
            EmployeeInput::invalid('request');
        }
        if ($contracts && ! $request->isJson()) {
            EmployeeInput::invalid('request');
        }
        if ($request->isJson()) {
            if ($files !== []) {
                EmployeeInput::invalid('photo');
            }
            try {
                $body = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                abort(400);
            }
            if (! $body instanceof stdClass) {
                EmployeeInput::invalid('request');
            }
            $data = get_object_vars($body);
        } elseif ($multipart && ($create || $override)) {
            $data = $request->request->all();
            if ($override) {
                unset($data['_method']);
            }
            // Native PHP may collapse duplicate parts before Laravel receives
            // them. Validate retained parts and UPLOAD_ERR_* without a new parser.
            if ($_FILES !== []) {
                $native = $_FILES['photo'] ?? null;
                if (array_keys($_FILES) !== ['photo'] || ! is_array($native)
                    || ! is_string($native['name'] ?? null) || ($native['error'] ?? null) !== UPLOAD_ERR_OK) {
                    EmployeeInput::invalid('photo');
                }
            }
            if (array_key_exists('photo', $data)) {
                EmployeeInput::invalid('photo');
            }
            if ($files !== []) {
                $file = $files['photo'] ?? null;
                if (array_keys($files) !== ['photo'] || ! $file instanceof UploadedFile || ! $file->isValid()
                    || ! is_int($file->getSize()) || $file->getSize() < 1 || $file->getSize() > ImageFormat::LIMIT) {
                    EmployeeInput::invalid('photo');
                }
            }
            if (array_key_exists('jobId', $data)) {
                $data['jobId'] = EmployeeInput::positiveToken($data['jobId']) ?? EmployeeInput::invalid('jobId');
            }
            foreach (['attendanceType' => ['1' => 1, '2' => 2], 'isActive' => ['0' => 0, '1' => 1]] as $field => $tokens) {
                if (array_key_exists($field, $data)) {
                    $value = $data[$field];
                    if (! is_string($value) || ! array_key_exists($value, $tokens)) {
                        EmployeeInput::invalid($field);
                    }
                    $data[$field] = $tokens[$value];
                }
            }
            if (array_key_exists('removePhoto', $data)) {
                $data['removePhoto'] = match ($data['removePhoto']) {
                    '1', 'true' => true,
                    '0', 'false' => false,
                    default => EmployeeInput::invalid('removePhoto'),
                };
            }
            if (($data['removePhoto'] ?? false) && $files !== []) {
                EmployeeInput::invalid('photo');
            }
        } else {
            EmployeeInput::invalid('request');
        }

        $request->attributes->set('employees_input', $data);

        return $next($request);
    }
}
