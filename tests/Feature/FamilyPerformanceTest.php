<?php

namespace Tests\Feature;

use App\Services\Images\ImageFormat;
use App\Services\Images\ImageNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\People\Services\Photos\ChildPhotoStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\AvatarFixtures;
use Tests\Support\FamilyHttpFixtures;

class FamilyPerformanceTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, FamilyHttpFixtures;

    private const COLUMNS = ['id', 'guardian_id', 'name', 'gender', 'birth_date', 'is_active'];

    #[DataProvider('scales')]
    public function test_measure_reads_and_writes_at_four_scales(int $size): void
    {
        $actor = $this->user('Family.Perf.Manager');
        $browser = $this->browser($this->server());
        $contender = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $this->assertSame(200, $contender->login($actor->username)->status);
        $distribution = $this->populateFamily($size);
        $path = '/api/v1/children';
        $readMetrics = [];
        $cases = [
            ['default', '', null, '-id', 1, 15],
            ['large_page', '?page=2&perPage=100', null, '-id', 2, 100],
            ['sort_name', '?sort=name&perPage=100', null, 'name', 1, 100],
            ['sort_name_desc', '?sort=-name', null, '-name', 1, 15],
            ['child_literal', '?'.http_build_query(['filter' => ['search' => '%_!']]), '%_!', '-id', 1, 15],
            ['guardian_name', '?'.http_build_query(['filter' => ['search' => 'Guardian Marker']]), 'Guardian Marker', '-id', 1, 15],
            ['guardian_phone', '?'.http_build_query(['filter' => ['search' => '01000000001']]), '01000000001', '-id', 1, 15],
            ['arabic_search', '?'.http_build_query(['filter' => ['search' => 'قياس']]), 'قياس', '-id', 1, 15],
            ['combined', '?'.http_build_query(['filter' => ['search' => '01000000001', 'guardianId' => '1', 'isActive' => '1', 'gender' => '1']]), '01000000001', '-id', 1, 15],
            ['no_match', '?filter[search]=NeverMatchSynthetic', 'NeverMatchSynthetic', '-id', 1, 15],
            ['past_page', '?page='.PHP_INT_MAX.'&perPage=100', null, '-id', PHP_INT_MAX, 100],
        ];
        foreach ($cases as [$kind, $suffix, $search, $sort, $page, $perPage]) {
            // Reconstruct reviewed SQL shapes using only fixed synthetic criteria.
            // No production request bindings or SQL text are emitted.
            $query = $this->expectedQuery($search, $kind === 'combined');
            $total = (int) (clone $query)->count();
            $last = max(1, intdiv($total, $perPage) + (int) ($total % $perPage !== 0));
            $pageQuery = (clone $query)->select(self::COLUMNS);
            if (in_array($sort, ['name', '-name'], true)) {
                $pageQuery->orderBy('name', $sort === 'name' ? 'asc' : 'desc')->orderBy('id');
            } else {
                $pageQuery->orderByDesc('id');
            }
            $ids = [];
            $plan = ['count' => $this->explainFamily((clone $query)->selectRaw('count(*) as aggregate'))];
            if ($total > 0 && $page <= $last) {
                $pageQuery->forPage($page, $perPage);
                $ids = $pageQuery->get()->pluck('id')->all();
                $plan['page'] = $this->explainFamily($pageQuery);
                $guardianIds = DB::table('children')->whereIn('id', $ids)->distinct()->pluck('guardian_id')->all();
                $plan['guardian_eager_load'] = $this->explainFamily(DB::table('guardians')->select(['id', 'name', 'phone', 'is_active'])->whereIn('id', $guardianIds));
            }
            $reads = $ids === [] ? 1 : 3;
            $metrics = $this->sampleFamilyRead($browser, $path.$suffix, $reads, function (AuthenticationHttpResponse $response) use ($ids, $total, $page, $perPage, $last): void {
                $body = $response->json();
                $this->assertSame('', $body['message']);
                $this->assertSame($ids, array_column($body['data']['items'], 'id'));
                $this->assertSame(['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $last], $body['data']['pagination']);
                foreach ($body['data']['items'] as $item) {
                    $this->assertSame(['id', 'name', 'gender', 'age', 'isActive', 'guardian'], array_keys($item));
                    $this->assertSame(['id', 'name', 'phone', 'isActive'], array_keys($item['guardian']));
                }
            });
            $readMetrics[$kind] = ['domain_selects' => $reads, 'total_matching' => $total, 'returned' => count($ids), 'plan' => $plan] + $metrics;
        }

        $detailPlan = $this->explainFamily(DB::table('children')->select(['id', 'guardian_id', 'name', 'gender', 'birth_date', 'relationship', 'notes', 'is_active', 'photo_path'])->where('id', 1)->limit(1));
        $this->assertSame('PRIMARY', $detailPlan[0]['key']);
        $readMetrics['detail'] = ['domain_selects' => 2, 'returned' => 1, 'plan' => [
            'child' => $detailPlan, 'guardian' => $this->explainFamily(DB::table('guardians')->select(['id', 'name', 'phone', 'address', 'is_active'])->whereIn('id', [1])),
        ]] + $this->sampleFamilyRead($browser, $path.'/1', 2, function (AuthenticationHttpResponse $response): void {
            $data = $response->json()['data'];
            $this->assertSame(1, $data['id']);
            $this->assertTrue($data['hasPhoto']);
            $this->assertSame(1, $data['guardian']['id']);
            $this->assertArrayNotHasKey('photo_path', $data);
        });
        $key = DB::table('children')->where('id', 1)->value('photo_path');
        $bytes = file_get_contents($this->barrierDir.'/child-photos/'.$key);
        $photoPlan = $this->explainFamily(DB::table('children')->select(['id', 'photo_path'])->where('id', 1)->limit(1));
        $this->assertSame('PRIMARY', $photoPlan[0]['key']);
        $readMetrics['photo'] = ['domain_selects' => 1, 'returned' => 1, 'plan' => $photoPlan] + $this->sampleFamilyRead($browser, $path.'/1/photo', 1, function (AuthenticationHttpResponse $response) use ($bytes): void {
            $this->assertSame($bytes, $response->body);
            $this->assertSame('image/png', $response->header('Content-Type'));
        });

        $activeQuery = DB::table('guardians')->select(['id', 'name', 'phone'])->where('is_active', 1)->orderBy('name')->orderBy('id');
        $linkedQuery = DB::table('guardians')->select(['id', 'name', 'phone'])->whereExists(static fn ($query) => $query->selectRaw('1')->from('children')->whereColumn('children.guardian_id', 'guardians.id'))->orderBy('name')->orderBy('id');
        $toOptions = static fn (Builder $query): array => $query->get()->map(static fn ($row): array => ['value' => (int) $row->id, 'label' => $row->name.' - '.$row->phone])->all();
        $active = $toOptions($activeQuery);
        $linked = $toOptions($linkedQuery);
        $this->assertCount($distribution['active_guardians'], $active);
        $this->assertCount($distribution['linked_guardians'], $linked);
        $all = [
            ['label' => 'guardians', 'options' => $active],
            ['label' => 'childFilterGuardians', 'options' => $linked],
        ];
        $enumKeys = 'genders,guardianRelationships,peopleStatuses';
        $enums = $browser->request('GET', '/api/v1/selects?selects='.$enumKeys)->json()['data'];
        $this->assertCount(3, $enums);
        foreach ([
            ['guardians', 'guardians', [$all[0]], 1, ['guardians' => $this->explainFamily($activeQuery)]],
            ['linked_guardians', 'childFilterGuardians', [$all[1]], 1, ['linked' => $this->explainFamily($linkedQuery)]],
            ['enum_selects', $enumKeys, $enums, 0, []],
            ['batch_selects', 'guardians,childFilterGuardians,'.$enumKeys, [...$all, ...$enums], 2, ['guardians' => $this->explainFamily($activeQuery), 'linked' => $this->explainFamily($linkedQuery)]],
        ] as [$kind, $keys, $expected, $reads, $plan]) {
            $readMetrics[$kind] = ['domain_selects' => $reads, 'returned_options' => array_sum(array_map(static fn ($entry) => count($entry['options']), $expected)), 'plan' => $plan]
                + $this->sampleFamilyRead($browser, '/api/v1/selects?selects='.$keys, $reads, function (AuthenticationHttpResponse $response) use ($expected, $reads): void {
                    $this->assertSame($expected, $response->json()['data']);
                    $this->assertSame((string) $reads, $response->header('X-Test-Select-Reads'));
                    $this->assertSame('0', $response->header('X-Test-Select-Has-Limit'));
                });
        }
        $this->assertSame($size, DB::table('children')->count());
        foreach ($readMetrics as $kind => $metrics) {
            $this->emitFamily('FAMILY_READ_PERF', ['size' => $size, 'case' => $kind] + $metrics);
        }

        $writeMetrics = [];
        $image = AvatarFixtures::image('png', 1024, 768);
        for ($n = 1; $n <= 3; $n++) {
            $options = $this->performanceOptions();
            $fields = ['name' => 'Measured existing '.$n, 'gender' => 1, 'guardianId' => 1];
            $writeMetrics['create_existing'][] = $this->measureFamilyWrite($browser, 'POST', $path, $fields, 201, $options);
            $this->assertSame(1, DB::table('children')->where('name', $fields['name'])->value('guardian_id'));
            $phone = '99'.str_pad((string) $n, 9, '0', STR_PAD_LEFT);
            $fields = ['name' => 'Measured new '.$n, 'gender' => 2, 'guardian' => ['name' => 'Measured guardian '.$n, 'phone' => $phone]];
            $writeMetrics['create_new_guardian'][] = $this->measureFamilyWrite($browser, 'POST', $path, $fields, 201, $options);
            $guardian = (int) DB::table('guardians')->where('phone', $phone)->value('id');
            $this->assertGreaterThan(0, $guardian);
            $this->assertSame($guardian, DB::table('children')->where('name', $fields['name'])->value('guardian_id'));
            $writeMetrics['update'][] = $this->measureFamilyWrite($browser, 'PUT', $path.'/1', ['name' => 'Measured update '.$n, 'gender' => 1], 200, $options);
            $this->assertSame('Measured update '.$n, DB::table('children')->where('id', 1)->value('name'));
            $writeMetrics['reassign'][] = $this->measureFamilyWrite($browser, 'PUT', $path.'/1/guardian', ['guardianId' => $guardian, 'relationship' => $n], 200, $options);
            $this->assertSame($guardian, DB::table('children')->where('id', 1)->value('guardian_id'));
            $writeMetrics['guardian_update'][] = $this->measureFamilyWrite($browser, 'PUT', '/api/v1/guardians/'.$guardian, ['name' => 'Measured edited guardian '.$n, 'phone' => $phone], 200, $options);
            $writeMetrics['status'][] = $this->measureFamilyWrite($browser, 'PUT', $path.'/1/status', ['isActive' => $n % 2 === 1 ? 0 : 1], 200, $options);
            $previous = DB::table('children')->where('id', 1)->value('photo_path');
            $upload = $this->familyUpload(['_method' => 'PUT', 'name' => 'Measured update '.$n, 'gender' => '1'], $image, 'family-real-performance');
            unset($upload['headers']['X-Identity-Test-Inspect']);
            $photoMetrics = $this->measureFamilyWrite($browser, 'POST', $path.'/1', null, 200, $upload);
            $key = DB::table('children')->where('id', 1)->value('photo_path');
            $this->assertNotSame($previous, $key);
            $this->assertFileDoesNotExist($this->barrierDir.'/child-photos/'.$previous);
            $file = $this->barrierDir.'/child-photos/'.$key;
            $this->assertFileExists($file);
            $photoMetrics['input_bytes'] = strlen($image);
            $photoMetrics['normalized_bytes'] = filesize($file);
            $writeMetrics['photo_replace'][] = $photoMetrics;
            $created = (int) DB::table('children')->where('name', 'Measured existing '.$n)->value('id');
            $writeMetrics['delete'][] = $this->measureFamilyWrite($browser, 'DELETE', $path.'/'.$created, null, 200, $options);
            $this->assertFalse(DB::table('children')->where('id', $created)->exists());
        }
        $this->assertSame($size + 3, DB::table('children')->count());
        foreach ($writeMetrics as $kind => $samples) {
            $this->emitFamily('FAMILY_WRITE_PERF', ['size' => $size, 'case' => $kind, 'samples' => $samples] + $this->summarizeFamily($samples, ['wall_ms', 'manager_wait_ms', 'manager_span_ms', 'transaction_ms', 'commit_ms']));
        }

        $contention = [];
        for ($n = 1; $n <= 3; $n++) {
            $start = hrtime(true);
            [$one, $two] = $this->race(
                $browser->prepare('PUT', $path.'/1', ['name' => 'Measured held '.$n, 'gender' => 1], $this->performanceOptions('first', true)),
                $contender->prepare('PUT', $path.'/2', ['name' => 'Measured waiting '.$n, 'gender' => 2], $this->performanceOptions('second')),
                'manager',
            );
            $elapsed = (hrtime(true) - $start) / 1000000;
            $this->familyCommitted($one);
            $this->familyCommitted($two);
            $this->assertSame('Measured held '.$n, DB::table('children')->where('id', 1)->value('name'));
            $this->assertSame('Measured waiting '.$n, DB::table('children')->where('id', 2)->value('name'));
            $contention[] = ['pair_wall_ms' => round($elapsed, 3), 'pair_operations_per_second' => round(2000 / $elapsed, 3), 'first' => $this->familyLockMetrics($one), 'second' => $this->familyLockMetrics($two)];
        }
        $this->emitFamily('FAMILY_CONTENTION_PERF', ['size' => $size, 'samples' => $contention, 'scope' => 'deliberate test barrier; two clients, not organic production load'] + $this->summarizeFamily($contention, ['pair_wall_ms', 'pair_operations_per_second']));
        $this->emitFamily('FAMILY_PERF_SCALE', ['size' => $size, 'distribution' => $distribution, 'read_cases' => count($readMetrics), 'write_cases' => count($writeMetrics), 'samples_per_case' => 3, 'mysql' => DB::selectOne('SELECT VERSION() AS version')->version, 'php' => PHP_VERSION, 'scope' => 'guarded synthetic CI only; no production SLA']);
    }

    public static function scales(): array
    {
        return [[200], [500], [2000], [10000]];
    }

    public function test_measure_bounded_image_processing(): void
    {
        foreach (['png', 'jpg', 'webp'] as $format) {
            $source = AvatarFixtures::image($format, 2048, 2048);
            $this->assertLessThanOrEqual(ImageFormat::LIMIT, strlen($source));
            $samples = [];
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                $output = (new ImageNormalizer)->normalize($source, $format);
                $samples[] = round((hrtime(true) - $start) / 1000000, 3);
                $this->assertSame([512, 512], array_slice(getimagesizefromstring($output->bytes), 0, 2));
                $this->assertSame($format, $output->extension);
            }
            $this->emitFamily('FAMILY_IMAGE_PERF', ['format' => $format, 'source_dimensions' => [2048, 2048], 'output_dimensions' => [512, 512], 'input_bytes' => strlen($source), 'normalized_bytes' => strlen($output->bytes), 'samples_ms' => $samples, 'normalize_ms' => $this->familySummary($samples)]);
        }
    }

    private function populateFamily(int $size): array
    {
        $linked = intdiv($size + 2, 3);
        $guardians = $linked + max(1, intdiv($linked, 5));
        $rows = [];
        for ($i = 1; $i <= $guardians; $i++) {
            $rows[] = [
                'id' => $i, 'name' => ($i % 7 === 0 ? 'Guardian Marker ' : ($i % 2 === 0 ? 'ولي قياس ' : 'Family Guardian ')).$i,
                'phone' => '01'.str_pad((string) $i, 9, '0', STR_PAD_LEFT),
                'address' => $i % 3 === 0 ? 'Synthetic address '.$i : null,
                'is_active' => $i % 5 === 0 ? 0 : 1,
            ];
            if (count($rows) === 200 || $i === $guardians) {
                DB::table('guardians')->insert($rows);
                $rows = [];
            }
        }
        config()->set('filesystems.disks.people-child-photos.root', $this->barrierDir.'/child-photos');
        $storage = app(ChildPhotoStorage::class);
        $image = (new ImageNormalizer)->normalize(AvatarFixtures::image('png'), 'png');
        $photos = 0;
        for ($i = 1; $i <= $size; $i++) {
            $key = null;
            if ($i === 1 || $i % 100 === 0) {
                $key = $storage->stage($image);
                $photos++;
            }
            $rows[] = [
                'id' => $i, 'guardian_id' => intdiv($i - 1, 3) + 1,
                'name' => ($i % 10 === 0 ? 'Child %_! ' : ($i % 2 === 0 ? 'قياس طفل ' : 'Family Child ')).$i,
                'gender' => $i % 2 === 0 ? 2 : 1,
                'birth_date' => $i % 3 === 0 ? null : '2020-02-29',
                'relationship' => $i % 3 === 0 ? null : 1,
                'notes' => $i % 7 === 0 ? 'Synthetic note '.$i : null,
                'is_active' => $i % 4 === 0 ? 0 : 1,
                'photo_path' => $key,
            ];
            if (count($rows) === 200 || $i === $size) {
                DB::table('children')->insert($rows);
                $rows = [];
            }
        }
        $this->assertSame($size, DB::table('children')->count());
        $this->assertSame($guardians, DB::table('guardians')->count());
        $this->assertSame($linked, DB::table('children')->distinct()->count('guardian_id'));
        $this->assertSame($photos, DB::table('children')->whereNotNull('photo_path')->count());
        $this->assertSame(intdiv($size, 4), DB::table('children')->where('is_active', 0)->count());
        $this->assertSame($guardians - intdiv($guardians, 5), DB::table('guardians')->where('is_active', 1)->count());

        return ['children' => $size, 'guardians' => $guardians, 'active_guardians' => $guardians - intdiv($guardians, 5), 'linked_guardians' => $linked, 'unlinked_guardians' => $guardians - $linked, 'inactive_children' => intdiv($size, 4), 'photos' => $photos];
    }

    private function expectedQuery(?string $search, bool $combined): Builder
    {
        $query = DB::table('children');
        if ($search !== null) {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(static function (Builder $group) use ($pattern, $search): void {
                $group->whereRaw("children.name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereExists(static function (Builder $guardian) use ($pattern, $search): void {
                        $guardian->selectRaw('*')->from('guardians')->whereColumn('children.guardian_id', 'guardians.id')
                            ->where(static function (Builder $names) use ($pattern, $search): void {
                                $names->whereRaw("guardians.name LIKE ? ESCAPE '!'", [$pattern]);
                                if (preg_match('/\A[\x00-\x7f]+\z/', $search) === 1) {
                                    $names->orWhereRaw("guardians.phone LIKE ? ESCAPE '!'", [$pattern]);
                                }
                            });
                    });
            });
        }
        if ($combined) {
            $query->where('children.guardian_id', 1)->where('children.is_active', 1)->where('children.gender', 1);
        }

        return $query;
    }

    private function explainFamily(Builder $query): array
    {
        $rows = DB::select('EXPLAIN '.$query->toSql(), $query->getBindings());
        $this->assertNotEmpty($rows);

        return array_map(static fn ($row): array => array_intersect_key((array) $row, array_flip(['id', 'select_type', 'table', 'type', 'possible_keys', 'key', 'rows', 'filtered', 'Extra'])), $rows);
    }

    private function performanceOptions(?string $barrier = null, bool $hold = false): array
    {
        $headers = ['X-Identity-Test-Mode' => $hold ? 'family-real-performance-hold-update' : 'family-real-performance'];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }

    private function sampleFamilyRead(AuthenticationBrowser $browser, string $path, int $reads, callable $verify): array
    {
        $samples = [];
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $response = $browser->request('GET', $path, options: $this->performanceOptions());
            $wall = round((hrtime(true) - $start) / 1000000, 3);
            $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
            $this->assertSame((string) $reads, $response->header('X-Test-Family-Reads'));
            $this->assertSame('0', $response->header('X-Test-Family-Writes'));
            $verify($response);
            $samples[] = ['wall_ms' => $wall] + $this->familyHttpMetrics($response);
        }

        return ['samples' => $samples] + $this->summarizeFamily($samples, ['wall_ms', 'php_peak_bytes', 'total_http_queries', 'handler_reads', 'response_bytes']);
    }

    private function measureFamilyWrite(AuthenticationBrowser $browser, string $method, string $path, ?array $data, int $status, array $options): array
    {
        $before = DB::table('children')->count();
        $start = hrtime(true);
        $response = $browser->request($method, $path, $data, $options);
        $elapsed = round((hrtime(true) - $start) / 1000000, 3);
        $this->familyCommitted($response, $status);

        return ['rows_before' => $before, 'wall_ms' => $elapsed] + $this->familyLockMetrics($response);
    }

    private function familyHttpMetrics(AuthenticationHttpResponse $response): array
    {
        $metrics = ['response_bytes' => strlen($response->body)];
        foreach (['php_peak_bytes' => 'Php-Peak-Bytes', 'total_http_queries' => 'Query-Count', 'handler_reads' => 'Family-Handler-Reads'] as $key => $header) {
            $value = $response->header('X-Test-'.$header);
            $this->assertNotNull($value);
            $this->assertGreaterThanOrEqual(0, (int) $value);
            $metrics[$key] = (int) $value;
        }
        $this->assertGreaterThan(0, $metrics['php_peak_bytes']);
        $this->assertGreaterThan(0, $metrics['total_http_queries']);
        $this->assertGreaterThan(0, $metrics['response_bytes']);

        return $metrics;
    }

    private function familyLockMetrics(AuthenticationHttpResponse $response): array
    {
        $metrics = $this->familyHttpMetrics($response);
        foreach (['manager_wait_ms' => 'Lock-Wait-Ms', 'manager_span_ms' => 'Lock-Span-Ms', 'transaction_ms' => 'Transaction-Ms', 'commit_ms' => 'Commit-Ms'] as $key => $header) {
            $value = $response->header('X-Test-Family-'.$header);
            $this->assertNotNull($value, $header);
            $this->assertGreaterThanOrEqual(0, (float) $value);
            $metrics[$key] = (float) $value;
        }
        $metrics['domain_reads'] = (int) $response->header('X-Test-Family-Reads');
        $metrics['domain_writes'] = (int) $response->header('X-Test-Family-Writes');
        $this->assertGreaterThan(0, $metrics['domain_writes']);

        return $metrics;
    }

    private function summarizeFamily(array $samples, array $keys): array
    {
        $summary = [];
        foreach ($keys as $key) {
            $summary[$key] = $this->familySummary(array_column($samples, $key));
        }

        return $summary;
    }

    private function familySummary(array $values): array
    {
        sort($values, SORT_NUMERIC);

        return ['median' => $values[intdiv(count($values), 2)], 'max' => max($values)];
    }

    private function emitFamily(string $marker, array $metrics): void
    {
        fwrite(STDOUT, $marker.' '.json_encode($metrics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }
}
