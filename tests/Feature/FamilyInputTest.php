<?php

namespace Tests\Feature;

use Illuminate\Validation\ValidationException;
use Modules\People\Support\ChildInput;
use Modules\People\Support\FamilyInput;
use Modules\People\Support\GuardianInput;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FamilyInputTest extends TestCase
{
    public function test_exact_canonical_types_text_and_full_replacement(): void
    {
        $fields = ChildInput::store([
            'name' => "\u{00A0}طفل تجريبي\u{2003}", 'gender' => 1,
            'guardian' => ['name' => ' ولي الأمر ', 'phone' => ' 01000001234 ', 'address' => '  '],
            'birthDate' => '2000-02-29', 'relationship' => 11, 'notes' => '  ملاحظات  ',
            'photo' => null,
        ], '2026-11-29');
        $this->assertSame([
            'name' => 'طفل تجريبي', 'gender' => 1, 'birthDate' => '2000-02-29',
            'relationship' => 11, 'notes' => 'ملاحظات',
            'guardian' => ['name' => 'ولي الأمر', 'phone' => '01000001234', 'address' => null],
        ], $fields);
        $this->assertSame($fields, ChildInput::store($fields, '2026-11-29'));
        $this->assertSame([
            'name' => 'Child', 'gender' => 2, 'birthDate' => null, 'relationship' => null, 'notes' => null, 'removePhoto' => false,
        ], ChildInput::update(['name' => 'Child', 'gender' => 2, 'photo' => null]));
        $this->assertSame(['guardianId' => PHP_INT_MAX, 'relationship' => null], ChildInput::changeGuardian(['guardianId' => PHP_INT_MAX]));
        $this->assertSame(['isActive' => 0], ChildInput::status(['isActive' => 0]));
        $this->assertSame(['isActive' => 1], GuardianInput::status(['isActive' => 1]));
        $this->assertSame('1000-01-01', ChildInput::update(['name' => 'Child', 'gender' => 1, 'birthDate' => '1000-01-01'])['birthDate']);
        $this->assertSame(PHP_INT_MAX, FamilyInput::positiveToken((string) PHP_INT_MAX));
        foreach (['0', '01', '-1', '+1', '1.0', '1e2', ' 1', '١', (string) PHP_INT_MAX.'0', 1, []] as $token) {
            $this->assertNull(FamilyInput::positiveToken($token));
        }
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_canonical_inputs_are_rejected(string $method, array $data): void
    {
        $this->expectException(ValidationException::class);
        match ($method) {
            'store' => ChildInput::store($data, '2026-11-29'),
            'update' => ChildInput::update($data, '2026-11-29'),
            'change' => ChildInput::changeGuardian($data),
            'child-status' => ChildInput::status($data),
            'guardian-status' => GuardianInput::status($data),
            'guardian' => GuardianInput::validate($data),
        };
    }

    public static function invalidPayloads(): array
    {
        $base = ['name' => 'Child', 'gender' => 1, 'guardianId' => 1];
        $ordinary = ['name' => 'Child', 'gender' => 1];
        $cases = [];
        foreach ([['name' => ''], ['name' => str_repeat('ع', 256)], ['name' => "\xFF"], ['gender' => '1'], ['gender' => 1.0], ['gender' => true], ['gender' => 0], ['guardianId' => null], ['guardianId' => '1'], ['guardianId' => 0], ['guardianId' => 1.0], ['guardian' => null], ['guardian' => ['name' => 'Guardian', 'phone' => '01000000001']], ['relationship' => ''], ['relationship' => 12], ['relationship' => false], ['birthDate' => ''], ['birthDate' => '0999-12-31'], ['birthDate' => '2026-11-30'], ['birthDate' => '2023-02-29'], ['birthDate' => '2020-2-01'], ['birthDate' => '2020-01-01T00:00:00Z'], ['notes' => str_repeat('ع', 2001)], ['photo' => 'base64'], ['photoPath' => null], ['isActive' => 1]] as $patch) {
            $cases[] = ['store', array_replace($base, $patch)];
        }
        $cases[] = ['store', $ordinary];
        foreach ([['guardianId' => 1], ['guardian' => null], ['isActive' => 0], ['removePhoto' => null], ['removePhoto' => 'true'], ['photo' => []]] as $patch) {
            $cases[] = ['update', $ordinary + $patch];
        }
        foreach ([null, true, '1', 1.0, 2] as $value) {
            $cases[] = ['child-status', ['isActive' => $value]];
            $cases[] = ['guardian-status', ['isActive' => $value]];
        }
        foreach ([10000000000, '0100000000', '٠١٠٠٠٠٠٠٠٠١', '01000 00001', '0100000000a', null] as $phone) {
            $cases[] = ['guardian', ['name' => 'Guardian', 'phone' => $phone]];
        }
        $cases[] = ['guardian', ['name' => 'Guardian', 'phone' => '01000000001', 'address' => str_repeat('ع', 501)]];
        $cases[] = ['change', ['guardian' => ['name' => 'Guardian', 'phone' => '01000000001', 'isActive' => 1]]];
        $cases[] = ['change', ['guardian' => [], 'relationship' => 1]];
        $cases[] = ['change', ['guardianId' => 1, 'name' => 'Child']];

        return $cases;
    }
}
