<?php

namespace Tests\Feature;

use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Services\Photos\EmployeePhotoStorage;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\AvatarFixtures;
use Tests\Support\EmployeeHttpFixtures;
use Tests\Support\EmployeePhotoFixture;

class EmployeePerformanceTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, EmployeeHttpFixtures;

    #[DataProvider('scales')]
    public function test_measure_native_employee_reads_writes_and_contention_at_four_scales(int $size): void
    {
        $founder = $this->user('Employees.Perf.Founder');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($founder->username)->status);
        $jobs = max(10, intdiv($size, 5));
        $linked = intdiv($size, 10);
        $role = Role::findByName('reception', 'web');
        $jobRows = [];
        for ($i = 1; $i <= $jobs; $i++) {
            $jobRows[] = ['id' => $i, 'name' => sprintf('Benchmark job %05d', $i), 'is_active' => 1];
        }
        foreach (array_chunk($jobRows, 200) as $chunk) {
            DB::table('jobs')->insert($chunk);
        }
        $users = [];
        $members = [];
        for ($i = 1; $i <= $linked; $i++) {
            $users[] = ['id' => $i + 1, 'name' => 'Linked employee '.$i, 'username' => 'Perf.Linked.'.$i, 'password' => $founder->password, 'is_active' => true];
            $members[] = ['role_id' => $role->id, 'model_type' => (new User)->getMorphClass(), 'model_id' => $i + 1];
        }
        foreach (array_chunk($users, 200) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        foreach (array_chunk($members, 200) as $chunk) {
            DB::table('model_has_roles')->insert($chunk);
        }
        $rows = [];
        for ($i = 1; $i <= $size; $i++) {
            $rows[] = [
                'id' => $i, 'job_id' => ($i - 1) % $jobs + 1, 'user_id' => $i <= $linked ? $i + 1 : null,
                'name' => $i <= $linked ? 'Linked employee '.$i : ($i % 7 === 0 ? 'Literal %_! ' : ($i % 2 === 0 ? 'قياس موظف ' : 'Benchmark employee ')).$i,
                'phone' => '01'.str_pad((string) $i, 9, '0', STR_PAD_LEFT),
                'attendance_type' => $i % 2 + 1, 'is_active' => $i <= $linked || $i % 4 !== 0 ? 1 : 0,
            ];
            if (count($rows) === 200 || $i === $size) {
                DB::table('employees')->insert($rows);
                $rows = [];
            }
        }
        $this->assertSame($size, DB::table('employees')->count());
        $this->assertSame($linked, DB::table('employees')->whereNotNull('user_id')->count());
        $this->assertSame($jobs, DB::table('jobs')->count());
        $cases = [
            ['default', [], null, false],
            ['large_page', ['perPage' => 100, 'page' => 2], null, false],
            ['name_sort', ['sort' => 'name', 'perPage' => 100], null, false],
            ['literal', ['filter' => ['search' => '%_!']], '%_!', false],
            ['phone', ['filter' => ['search' => '010000000']], '010000000', false],
            ['arabic', ['filter' => ['search' => 'قياس']], 'قياس', false],
            ['combined', ['filter' => ['jobId' => 1, 'attendanceType' => 2, 'isActive' => 1]], null, true],
            ['empty', ['filter' => ['search' => 'NeverMatchSynthetic']], 'NeverMatchSynthetic', false],
            ['past_page', ['page' => PHP_INT_MAX], null, false],
        ];
        foreach ($cases as [$kind, $params, $search, $combined]) {
            $query = DB::table('employees');
            if ($search !== null) {
                $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(static function (Builder $group) use ($pattern, $search): void {
                    $group->whereRaw("employees.name LIKE ? ESCAPE '!'", [$pattern]);
                    if (preg_match('/\A[\x00-\x7f]+\z/', $search) === 1) {
                        $group->orWhereRaw("employees.phone LIKE ? ESCAPE '!'", [$pattern]);
                    }
                });
            }
            if ($combined) {
                $query->where('job_id', 1)->where('attendance_type', 2)->where('is_active', 1);
            }
            $total = $query->count();
            $page = $params['page'] ?? 1;
            $perPage = $params['perPage'] ?? 15;
            $last = max(1, (int) ceil($total / $perPage));
            $pageQuery = (clone $query)->select(['id', 'name', 'phone', 'job_id', 'attendance_type', 'photo_path', 'is_active']);
            if (($params['sort'] ?? null) === 'name') {
                $pageQuery->orderBy('name')->orderBy('id');
            } else {
                $pageQuery->orderByDesc('id');
            }
            $plans = ['count' => $this->explain((clone $query)->selectRaw('count(*) as aggregate'))];
            $expected = [];
            if ($total > 0 && $page <= $last) {
                $pageQuery->forPage($page, $perPage);
                $expected = $pageQuery->pluck('id')->all();
                $plans['page'] = $this->explain($pageQuery);
                $jobIds = DB::table('employees')->whereIn('id', $expected)->distinct()->pluck('job_id')->all();
                $plans['job'] = $this->explain(DB::table('jobs')->select(['id', 'name'])->whereIn('id', $jobIds));
            }
            $metrics = $this->read($a, '/api/v1/employees?'.http_build_query($params), $expected === [] ? 1 : 3, 0, function (AuthenticationHttpResponse $response) use ($expected, $total, $page, $perPage, $last): void {
                $data = $response->json()['data'];
                $this->assertSame($expected, array_column($data['items'], 'id'));
                $this->assertSame(['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $last], $data['pagination']);
                foreach ($data['items'] as $item) {
                    $this->assertArrayNotHasKey('account', $item);
                    $this->assertArrayNotHasKey('userId', $item);
                }
            });
            $this->emit('EMPLOYEE_READ_PERF', ['size' => $size, 'case' => $kind, 'plans' => $plans, 'returned' => count($expected)] + $metrics);
        }
        foreach ([['jobs', '/api/v1/jobs?perPage=100', 2, 0], ['job_detail', '/api/v1/jobs/1', 1, 0], ['linked_detail', '/api/v1/employees/1', 2, 2], ['unlinked_detail', '/api/v1/employees/'.$size, 2, 0], ['select_batch', '/api/v1/selects?selects=jobs,attendanceTypes,employeeStatuses,jobStatuses,roles', 1, 0]] as [$kind, $path, $reads, $accounts]) {
            $metrics = $this->read($a, $path, $reads, $accounts, function (AuthenticationHttpResponse $response) use ($kind, $jobs): void {
                if ($kind === 'linked_detail') {
                    $this->assertSame(2, $response->json()['data']['account']['userId']);
                }
                if ($kind === 'unlinked_detail') {
                    $this->assertNull($response->json()['data']['account']);
                }
                if ($kind === 'select_batch') {
                    $this->assertCount($jobs, $response->json()['data'][0]['options']);
                    $this->assertSame('0', $response->header('X-Test-Select-Has-Limit'));
                }
            });
            $this->emit('EMPLOYEE_READ_PERF', ['size' => $size, 'case' => $kind] + $metrics);
        }
        $samples = [];
        for ($i = 1; $i <= 3; $i++) {
            $create = $this->write($a, 'POST', '/api/v1/employees', $this->employeeFields(1, 'Measured employee '.$i), 201);
            $id = $create[0]->json()['data']['id'];
            $samples['employee_create'][] = $create[1];
            $path = '/api/v1/employees/'.$id;
            $samples['employee_update'][] = $this->write($a, 'PUT', $path, $this->employeeFields(1, 'Measured updated '.$i) + ['isActive' => 1])[1];
            $samples['employee_delete'][] = $this->write($a, 'DELETE', $path, null)[1];
            $id = $this->employeeRow(1, 'Measured account '.$i);
            $path = '/api/v1/employees/'.$id.'/account';
            $username = 'Perf.New.Account.'.$i;
            $samples['account_create'][] = $this->write($a, 'POST', $path, $this->employeeAccount($username), 201)[1];
            $samples['account_update'][] = $this->write($a, 'PUT', $path, array_replace($this->employeeAccount($username, true), ['email' => 'perf'.$i.'@example.test']))[1];
            $samples['account_disable'][] = $this->write($a, 'PUT', $path, array_replace($this->employeeAccount($username, true), ['email' => 'perf'.$i.'@example.test', 'isActive' => false]))[1];
            $samples['job_create'][] = $this->write($a, 'POST', '/api/v1/jobs', ['name' => 'Measured job '.$i], 201)[1];
            $job = DB::table('jobs')->where('name', 'Measured job '.$i)->value('id');
            $samples['job_update'][] = $this->write($a, 'PUT', '/api/v1/jobs/'.$job, ['name' => 'Measured edited job '.$i, 'isActive' => 0])[1];
            $samples['job_delete'][] = $this->write($a, 'DELETE', '/api/v1/jobs/'.$job, null)[1];
        }
        foreach ($samples as $case => $values) {
            $this->emit('EMPLOYEE_WRITE_PERF', ['size' => $size, 'case' => $case, 'samples' => $values, 'summary' => $this->summaries($values)]);
        }
        $contention = [];
        for ($i = 1; $i <= 3; $i++) {
            $start = hrtime(true);
            [$one, $two] = $this->race(
                $a->prepare('PUT', '/api/v1/employees/'.$size, $this->employeeFields(1, 'Contended first '.$i) + ['isActive' => 1], ['headers' => ['X-Identity-Test-Mode' => 'employees-real-performance-hold-update', 'X-Identity-Test-Barrier' => 'first']]),
                $b->prepare('PUT', '/api/v1/employees/'.$size, $this->employeeFields(1, 'Contended second '.$i) + ['isActive' => 1], ['headers' => ['X-Identity-Test-Mode' => 'employees-real-performance', 'X-Identity-Test-Barrier' => 'second']]),
                'manager',
            );
            $this->employeeCommitted($one);
            $this->employeeCommitted($two);
            $this->assertSame('Contended second '.$i, DB::table('employees')->where('id', $size)->value('name'));
            $contention[] = ['pair_wall_ms' => round((hrtime(true) - $start) / 1000000, 3), 'first' => $this->metrics($one, true), 'second' => $this->metrics($two, true)];
        }
        $this->emit('EMPLOYEE_CONTENTION_PERF', ['size' => $size, 'samples' => $contention, 'scope' => 'deliberate two-client test barrier, not production load']);
        $this->emit('EMPLOYEE_PERF_SCALE', ['size' => $size, 'jobs' => $jobs, 'linked_accounts' => $linked, 'read_cases' => count($cases) + 5, 'write_cases' => count($samples), 'samples_per_case' => 3, 'mysql' => DB::selectOne('SELECT VERSION() AS version')->version, 'php' => PHP_VERSION, 'scope' => 'guarded synthetic CI, no production SLA']);
    }

    public static function scales(): array
    {
        return [[200], [500], [2000], [10000]];
    }

    public function test_measure_normalization_publication_and_static_file_read(): void
    {
        EmployeePhotoFixture::configure($this->barrierDir.'/employee-storage');
        $storage = new EmployeePhotoStorage;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->assertIsString($address);
        $server = new Process([PHP_BINARY, '-S', $address, '-t', public_path()], $this->barrierDir);
        $server->start();
        try {
            $ready = false;
            $deadline = microtime(true) + 5;
            do {
                $client = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
                if (is_resource($client)) {
                    fclose($client);
                    $ready = true;
                    break;
                }
                usleep(20000);
            } while ($server->isRunning() && microtime(true) < $deadline);
            $this->assertTrue($ready);
            foreach (['jpg', 'png', 'webp'] as $extension) {
                $source = AvatarFixtures::image($extension, 2048, 2048);
                $samples = [];
                for ($i = 0; $i < 3; $i++) {
                    $start = hrtime(true);
                    $image = (new ImageNormalizer)->normalize($source, $extension);
                    $normalized = hrtime(true);
                    $key = $storage->stage($image);
                    $published = hrtime(true);
                    $bytes = file_get_contents(public_path('storage/employees/'.$key));
                    $read = hrtime(true);
                    $handle = curl_init('http://'.$address.'/storage/employees/'.$key);
                    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false]);
                    try {
                        $httpStart = hrtime(true);
                        $body = curl_exec($handle);
                        $httpEnd = hrtime(true);
                        $this->assertSame(200, curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
                        $this->assertSame(ImageFormat::mime($extension), curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
                        $this->assertSame($image->bytes, $body);
                    } finally {
                        curl_close($handle);
                    }
                    $this->assertSame($image->bytes, $bytes);
                    $this->assertSame([512, 512], array_slice(getimagesizefromstring($bytes), 0, 2));
                    $samples[] = ['normalize_ms' => round(($normalized - $start) / 1000000, 3), 'publish_ms' => round(($published - $normalized) / 1000000, 3), 'static_file_read_ms' => round(($read - $published) / 1000000, 3), 'static_http_ms' => round(($httpEnd - $httpStart) / 1000000, 3), 'bytes' => strlen($bytes)];
                    $storage->delete($key);
                }
                $this->emit('EMPLOYEE_IMAGE_PERF', ['format' => $extension, 'samples' => $samples, 'summary' => $this->summaries($samples), 'scope' => 'isolated native HTTP static serving on loopback, not production latency']);
            }
        } finally {
            $server->stop();
        }
    }

    private function explain(Builder $query): array
    {
        $rows = DB::select('EXPLAIN '.$query->toSql(), $query->getBindings());
        $this->assertNotEmpty($rows);

        return array_map(static fn ($row): array => array_intersect_key((array) $row, array_flip(['table', 'type', 'possible_keys', 'key', 'rows', 'filtered', 'Extra'])), $rows);
    }

    private function read(AuthenticationBrowser $browser, string $path, int $reads, int $accounts, callable $verify): array
    {
        $samples = [];
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $response = $browser->request('GET', $path, options: ['headers' => ['X-Identity-Test-Mode' => 'employees-real-performance']]);
            $elapsed = round((hrtime(true) - $start) / 1000000, 3);
            $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
            $this->assertSame((string) $reads, $response->header('X-Test-Employees-Reads'));
            $this->assertSame((string) $accounts, $response->header('X-Test-Employees-Account-Reads'));
            $verify($response);
            $samples[] = ['wall_ms' => $elapsed] + $this->metrics($response);
        }

        return ['samples' => $samples, 'summary' => $this->summaries($samples)];
    }

    private function write(AuthenticationBrowser $browser, string $method, string $path, ?array $data, int $status = 200): array
    {
        $start = hrtime(true);
        $response = $browser->request($method, $path, $data, ['headers' => ['X-Identity-Test-Mode' => 'employees-real-performance']]);
        $wall = round((hrtime(true) - $start) / 1000000, 3);
        $this->employeeCommitted($response, $status);

        return [$response, ['wall_ms' => $wall] + $this->metrics($response, true)];
    }

    private function metrics(AuthenticationHttpResponse $response, bool $write = false): array
    {
        $metrics = ['response_bytes' => strlen($response->body)];
        foreach (['Query-Count', 'Php-Peak-Bytes', 'Employees-Reads', 'Employees-Account-Reads', 'Employees-Handler-Reads', 'Employees-Writes'] as $key) {
            $value = $response->header('X-Test-'.$key);
            $this->assertNotNull($value, $key);
            $metrics[strtolower(str_replace('-', '_', $key))] = (int) $value;
        }
        if ($write) {
            foreach (['Lock-Wait-Ms', 'Lock-Span-Ms', 'Commit-Ms', 'Transaction-Ms'] as $key) {
                $value = $response->header('X-Test-Employees-'.$key);
                $this->assertNotNull($value, $key);
                $this->assertGreaterThanOrEqual(0, (float) $value);
                $metrics[strtolower(str_replace('-', '_', $key))] = (float) $value;
            }
        }

        return $metrics;
    }

    private function summaries(array $samples): array
    {
        $summary = [];
        foreach (array_keys($samples[0]) as $key) {
            $values = array_column($samples, $key);
            sort($values, SORT_NUMERIC);
            $summary[$key] = ['min' => min($values), 'median' => $values[intdiv(count($values), 2)], 'max' => max($values)];
        }

        return $summary;
    }

    private function emit(string $marker, array $data): void
    {
        fwrite(STDOUT, $marker.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }
}
