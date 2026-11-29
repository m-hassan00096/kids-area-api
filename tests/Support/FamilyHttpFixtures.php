<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

trait FamilyHttpFixtures
{
    private function familyGuardian(string $phone, int $active = 1, string $name = 'Guardian'): int
    {
        return (int) DB::table('guardians')->insertGetId(['name' => $name, 'phone' => $phone, 'is_active' => $active]);
    }

    private function familyChild(int $guardian, string $name = 'Child', int $active = 1): int
    {
        return (int) DB::table('children')->insertGetId(['name' => $name, 'guardian_id' => $guardian, 'gender' => 1, 'is_active' => $active]);
    }

    private function familyMode(string $mode, ?string $barrier = null): array
    {
        $headers = ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Inspect' => '1'];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }

    private function familyUpload(array $fields, ?string $bytes, string $mode = 'family-real-normal', ?string $barrier = null, string $filename = 'fixture.png', string $mime = 'image/png'): array
    {
        $boundary = 'kids-family-native-fixture';
        $body = '';
        foreach ($fields as $name => $value) {
            $value = is_bool($value) ? ($value ? 'true' : 'false') : $value;
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        if ($bytes !== null) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"{$filename}\"\r\nContent-Type: {$mime}\r\n\r\n{$bytes}\r\n";
        }
        $options = $this->familyMode($mode, $barrier);
        $options['headers']['Content-Type'] = 'multipart/form-data; boundary='.$boundary;

        return ['raw' => $body."--{$boundary}--\r\n", 'headers' => $options['headers']];
    }

    private function familySnapshot(): array
    {
        return [
            DB::table('guardians')->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all(),
            DB::table('children')->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all(),
        ];
    }

    private function familyCommitted(AuthenticationHttpResponse $response, int $status = 200): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertTrue($response->json()['success']);
        $this->assertSame([], $response->json()['data']);
        $this->assertSame('committed', $response->header('X-Test-Family-Outcome'));
    }

    private function familyConflict(AuthenticationHttpResponse $response, string $code, ?int $mysqlCode = null): void
    {
        $this->assertSame(409, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($code, $response->json()['errors']['code']);
        $this->assertSame('rolled_back', $response->header('X-Test-Family-Outcome'));
        if ($mysqlCode !== null) {
            $this->assertSame((string) $mysqlCode, $response->header('X-Test-Family-MySQL-Code'));
            $this->assertSame('1', $response->header('X-Test-Family-MySQL-Count'));
        }
    }
}
