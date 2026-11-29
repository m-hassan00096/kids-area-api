<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\People\Enums\ChildGender;
use Modules\People\Enums\ChildStatus;
use Modules\People\Enums\GuardianRelationship;
use Modules\People\Enums\GuardianStatus;
use Modules\People\Models\Child;
use Modules\People\Models\Customer;
use Modules\People\Models\Guardian;
use Modules\People\Providers\PeopleServiceProvider;

class FamilySchemaTest extends IdentityDatabaseTestCase
{
    public function test_discovered_migrations_match_preflight_columns_constraints_and_indexes(): void
    {
        $this->assertInstanceOf(PeopleServiceProvider::class, app()->getProvider(PeopleServiceProvider::class));
        $this->assertSame(13, DB::table('migrations')->count());
        $this->assertSame([
            '2026_11_29_000012_create_guardians_table',
            '2026_11_29_000013_create_children_table',
        ], DB::table('migrations')->orderByDesc('id')->limit(2)->pluck('migration')->reverse()->values()->all());
        $this->assertSame(0, DB::table('guardians')->count());
        $this->assertSame(0, DB::table('children')->count());
        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('identity_feature_provisions')->count());
        $this->assertSame(['id', 'name', 'mobile', 'is_active', 'created_at', 'updated_at'], Schema::getColumnListing('customers'));
        $db = DB::connection();

        $expectedColumns = [
            'guardians' => [
                'id' => ['bigint unsigned', 'NO', null, null],
                'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
                'phone' => ['varchar(11)', 'NO', 'ascii_bin', null],
                'address' => ['varchar(500)', 'YES', 'utf8mb4_unicode_ci', null],
                'is_active' => ['tinyint unsigned', 'NO', null, '1'],
                'created_at' => ['timestamp', 'YES', null, null],
                'updated_at' => ['timestamp', 'YES', null, null],
            ],
            'children' => [
                'id' => ['bigint unsigned', 'NO', null, null],
                'guardian_id' => ['bigint unsigned', 'NO', null, null],
                'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
                'gender' => ['tinyint unsigned', 'NO', null, null],
                'birth_date' => ['date', 'YES', null, null],
                'relationship' => ['tinyint unsigned', 'YES', null, null],
                'photo_path' => ['varchar(255)', 'YES', 'ascii_bin', null],
                'notes' => ['text', 'YES', 'utf8mb4_unicode_ci', null],
                'is_active' => ['tinyint unsigned', 'NO', null, '1'],
                'created_at' => ['timestamp', 'YES', null, null],
                'updated_at' => ['timestamp', 'YES', null, null],
            ],
        ];
        $expectedIndexes = [
            'guardians' => ['PRIMARY' => ['id'], 'uq_guardians_phone' => ['phone']],
            'children' => ['PRIMARY' => ['id'], 'uq_children_guardian_name' => ['guardian_id', 'name'], 'uq_children_photo_path' => ['photo_path']],
        ];
        $expectedChecks = [
            'guardians' => ['chk_guardians_name', 'chk_guardians_phone', 'chk_guardians_status'],
            'children' => ['chk_children_gender', 'chk_children_name', 'chk_children_notes', 'chk_children_relationship', 'chk_children_status'],
        ];
        $ddl = [];
        foreach ($expectedColumns as $table => $expected) {
            $metadata = $db->table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->orderBy('ORDINAL_POSITION')->get(['COLUMN_NAME as name', 'COLUMN_TYPE as type', 'IS_NULLABLE as nullable', 'COLLATION_NAME as collation_name', 'COLUMN_DEFAULT as default_value', 'EXTRA as extra']);
            $actual = [];
            foreach ($metadata as $column) {
                $actual[$column->name] = [$column->type, $column->nullable, $column->collation_name, $column->default_value === null ? null : (string) $column->default_value];
            }
            $this->assertTrue($actual === $expected && $metadata->first()->extra === 'auto_increment', 'Unexpected column metadata: '.$table.'.');
            $indexes = $db->table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME as name', 'COLUMN_NAME as column_name', 'NON_UNIQUE as non_unique']);
            $actualIndexes = [];
            foreach ($indexes as $index) {
                $this->assertTrue((int) $index->non_unique === 0, 'Unexpected nonunique index.');
                $actualIndexes[$index->name][] = $index->column_name;
            }
            $this->assertTrue($actualIndexes === $expectedIndexes[$table], 'Unexpected index inventory: '.$table.'.');
            $checks = $db->table('information_schema.TABLE_CONSTRAINTS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->where('CONSTRAINT_TYPE', 'CHECK')->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME as name', 'ENFORCED as enforced']);
            $this->assertTrue($checks->pluck('name')->all() === $expectedChecks[$table] && $checks->every(static fn (object $check): bool => $check->enforced === 'YES'), 'Unexpected CHECK inventory/enforcement: '.$table.'.');
            $tableMetadata = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->first(['ENGINE as engine', 'TABLE_COLLATION as collation_name']);
            $this->assertTrue($tableMetadata->engine === 'InnoDB' && $tableMetadata->collation_name === 'utf8mb4_unicode_ci', 'Unexpected table engine/collation.');
            $ddl[$table] = ['create' => (array) $db->selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96)), 'columns' => $actual, 'indexes' => $actualIndexes, 'checks' => $checks->all()];
        }
        $fk = $db->table('information_schema.REFERENTIAL_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'children')
            ->get(['CONSTRAINT_NAME as name', 'REFERENCED_TABLE_NAME as parent', 'UPDATE_RULE as update_rule', 'DELETE_RULE as delete_rule']);
        $this->assertTrue($fk->count() === 1 && $fk[0]->name === 'fk_children_guardian' && $fk[0]->parent === 'guardians'
            && $fk[0]->update_rule === 'RESTRICT' && $fk[0]->delete_rule === 'RESTRICT', 'Unexpected FK metadata.');
        $fkColumns = $db->table('information_schema.KEY_COLUMN_USAGE')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'children')
            ->where('CONSTRAINT_NAME', 'fk_children_guardian')->get(['COLUMN_NAME as source', 'REFERENCED_COLUMN_NAME as target']);
        $this->assertTrue($fkColumns->count() === 1 && $fkColumns[0]->source === 'guardian_id' && $fkColumns[0]->target === 'id', 'Unexpected FK columns.');
    }

    public function test_enums_labels_fillable_defaults_relationships_and_immutable_date(): void
    {
        app()->setLocale('ar');
        $this->assertSame([1, 2], array_column(ChildGender::cases(), 'value'));
        $this->assertSame([0, 1], array_column(ChildStatus::cases(), 'value'));
        $this->assertSame([0, 1], array_column(GuardianStatus::cases(), 'value'));
        $this->assertSame(range(1, 11), array_column(GuardianRelationship::cases(), 'value'));
        $this->assertSame(['ذكر', 'أنثى'], array_map(static fn (ChildGender $case): string => $case->label(), ChildGender::cases()));
        $this->assertSame(['غير نشط', 'نشط'], array_map(static fn (ChildStatus $case): string => $case->label(), ChildStatus::cases()));
        $this->assertSame(['غير نشط', 'نشط'], array_map(static fn (GuardianStatus $case): string => $case->label(), GuardianStatus::cases()));
        $this->assertSame(['الأب', 'الأم', 'الجد', 'الجدة', 'الأخ', 'الأخت', 'العم', 'العمة', 'الخال', 'الخالة', 'أخرى'], array_map(static fn (GuardianRelationship $case): string => $case->label(), GuardianRelationship::cases()));

        $guardian = new Guardian;
        $child = new Child;
        $this->assertSame(['name', 'phone', 'address'], $guardian->getFillable());
        $this->assertSame(['name', 'gender', 'birth_date', 'relationship', 'notes'], $child->getFillable());
        foreach (['id', 'is_active', 'created_at', 'updated_at', 'photo_path', 'guardian_id'] as $field) {
            $this->assertFalse($guardian->isFillable($field));
            $this->assertFalse($child->isFillable($field));
        }
        $this->assertSame(GuardianStatus::ACTIVE, $guardian->is_active);
        $this->assertSame(ChildStatus::ACTIVE, $child->is_active);
        $guardian = Guardian::query()->create(['name' => 'Synthetic guardian', 'phone' => '00000000001']);
        $other = Guardian::query()->create(['name' => 'Synthetic guardian', 'phone' => '00000000002', 'address' => 'Synthetic address']);
        Customer::query()->create(['name' => 'Synthetic independent customer', 'mobile' => '00000000001']);
        $child = new Child(['name' => 'Synthetic child', 'gender' => ChildGender::MALE, 'birth_date' => '2024-02-29', 'relationship' => GuardianRelationship::FATHER]);
        $child->guardian()->associate($guardian);
        $this->assertTrue($child->save());
        $sibling = $guardian->children()->create(['name' => 'Synthetic sibling', 'gender' => ChildGender::FEMALE]);
        $independent = $other->children()->create(['name' => 'Synthetic child', 'gender' => ChildGender::MALE]);
        $child = $child->fresh();
        $this->assertSame($guardian->id, $child->guardian->id);
        $this->assertSame([$child->id, $sibling->id], $guardian->children()->orderBy('id')->pluck('id')->all());
        $this->assertSame($other->id, $independent->fresh()->guardian_id);
        $this->assertSame(ChildGender::MALE, $child->gender);
        $this->assertSame(GuardianRelationship::FATHER, $child->relationship);
        $this->assertInstanceOf(CarbonImmutable::class, $child->birth_date);
        $this->assertSame('2024-02-29', $child->birth_date->format('Y-m-d'));
        $this->assertSame('UTC', $child->created_at->getTimezone()->getName());
        $this->assertSame('00000000001', $guardian->fresh()->phone);
        $this->assertSame(GuardianStatus::ACTIVE, $guardian->fresh()->is_active);
        $this->assertSame(ChildStatus::ACTIVE, $child->is_active);
        $this->assertNull($sibling->fresh()->relationship);
        $this->assertNull($sibling->fresh()->birth_date);
        $this->assertNull($sibling->fresh()->photo_path);
        $this->assertNull($guardian->fresh()->address);
        $guardian->is_active = GuardianStatus::INACTIVE;
        $this->assertTrue($guardian->save());
        $this->assertSame(ChildStatus::ACTIVE, $child->fresh()->is_active);
        $child->is_active = ChildStatus::INACTIVE;
        $this->assertTrue($child->save());
        $this->assertSame(ChildStatus::INACTIVE, $child->fresh()->is_active);
        $this->assertSame(ChildStatus::ACTIVE, $sibling->fresh()->is_active);
        $this->assertSame(1, (int) DB::table('children')->where('id', $sibling->id)->value('is_active'));
        $this->assertSame(0, (int) DB::table('guardians')->where('id', $guardian->id)->value('is_active'));
    }

    public function test_actual_migrations_enforce_named_constraints_and_preserve_rejected_rows(): void
    {
        $db = DB::connection();
        $guardian = static fn (string $phone, array $fields = []): int => $db->table('guardians')->insertGetId(array_replace(['name' => 'Synthetic guardian', 'phone' => $phone], $fields));
        $child = static fn (int $guardianId, string $name, array $fields = []): int => $db->table('children')->insertGetId(array_replace(['guardian_id' => $guardianId, 'name' => $name, 'gender' => 1], $fields));
        $a = $guardian('00000000001');
        $b = $guardian('00000000002', ['is_active' => 0]);
        $c = $child($a, 'Synthetic same name');
        $d = $child($b, 'Synthetic same name', ['gender' => 2, 'is_active' => 0, 'relationship' => 11, 'birth_date' => '1000-01-01', 'notes' => str_repeat('ع', 2000)]);
        $e = $child($a, 'Synthetic image', ['photo_path' => str_repeat('a', 32).'.jpg', 'birth_date' => '2024-02-29', 'relationship' => 1]);
        $this->assertTrue($db->table('guardians')->where('id', $a)->value('phone') === '00000000001'
            && (int) $db->table('guardians')->where('id', $a)->value('is_active') === 1
            && (int) $db->table('children')->where('id', $c)->value('is_active') === 1
            && $db->table('children')->where('id', $c)->value('birth_date') === null
            && $db->table('children')->where('id', $c)->value('relationship') === null
            && $db->table('children')->where('id', $c)->value('notes') === null
            && $db->table('children')->whereNull('photo_path')->count() === 2
            && $db->table('children')->where('id', $d)->value('birth_date') === '1000-01-01'
            && $db->table('children')->where('id', $e)->value('birth_date') === '2024-02-29', 'Valid fixture values/defaults changed.');

        $fixtureSnapshot = static fn (): array => [$db->table('guardians')->orderBy('id')->get()->all(), $db->table('children')->orderBy('id')->get()->all()];
        $fixtureBefore = $fixtureSnapshot();
        $cases = [
            ['duplicate_phone_active', fn () => $guardian('00000000001'), 1062, 'uq_guardians_phone'],
            ['duplicate_phone_inactive', fn () => $guardian('00000000002'), 1062, 'uq_guardians_phone'],
            ['duplicate_phone_update', fn () => $db->table('guardians')->where('id', $a)->update(['phone' => '00000000002']), 1062, 'uq_guardians_phone'],
            ['guardian_phone_null', fn () => $guardian('00000000003', ['phone' => null]), 1048, null],
            ['guardian_phone_short', fn () => $guardian('0000000000'), 3819, 'chk_guardians_phone'],
            ['guardian_phone_long', fn () => $guardian('000000000003'), 1406, null],
            ['guardian_phone_letter', fn () => $guardian('0000000000a'), 3819, 'chk_guardians_phone'],
            ['guardian_phone_space', fn () => $guardian('00000 00000'), 3819, 'chk_guardians_phone'],
            ['guardian_phone_newline', fn () => $guardian("0000000000\n"), 3819, 'chk_guardians_phone'],
            ['guardian_phone_non_ascii', fn () => $guardian('٠٠٠٠٠٠٠٠٠٠٣'), [1366, 3854, 3988], null],
            ['guardian_blank_name', fn () => $guardian('00000000003', ['name' => '   ']), 3819, 'chk_guardians_name'],
            ['guardian_invalid_status', fn () => $guardian('00000000003', ['is_active' => 2]), 3819, 'chk_guardians_status'],
            ['guardian_long_address', fn () => $guardian('00000000003', ['address' => str_repeat('x', 501)]), 1406, null],
            ['duplicate_child_active', fn () => $child($a, 'Synthetic same name'), 1062, 'uq_children_guardian_name'],
            ['duplicate_child_inactive', fn () => $child($b, 'Synthetic same name'), 1062, 'uq_children_guardian_name'],
            ['duplicate_child_rename', fn () => $db->table('children')->where('id', $e)->update(['name' => 'Synthetic same name']), 1062, 'uq_children_guardian_name'],
            ['duplicate_child_reassociate', fn () => $db->table('children')->where('id', $d)->update(['guardian_id' => $a]), 1062, 'uq_children_guardian_name'],
            ['duplicate_photo', fn () => $child($b, 'Synthetic duplicate photo', ['photo_path' => str_repeat('a', 32).'.jpg']), 1062, 'uq_children_photo_path'],
            ['child_guardian_missing', fn () => $child(99999999, 'Synthetic orphan'), 1452, 'fk_children_guardian'],
            ['guardian_delete_restricted', fn () => $db->table('guardians')->where('id', $a)->delete(), 1451, 'fk_children_guardian'],
            ['guardian_pk_update_restricted', fn () => $db->table('guardians')->where('id', $a)->update(['id' => 99999999]), 1451, 'fk_children_guardian'],
            ['child_blank_name', fn () => $child($a, '   '), 3819, 'chk_children_name'],
            ['child_long_name', fn () => $child($a, str_repeat('x', 256)), 1406, null],
            ['child_gender_zero', fn () => $child($a, 'Synthetic invalid gender', ['gender' => 0]), 3819, 'chk_children_gender'],
            ['child_gender_three', fn () => $child($a, 'Synthetic invalid gender', ['gender' => 3]), 3819, 'chk_children_gender'],
            ['child_relationship_zero', fn () => $child($a, 'Synthetic invalid relation', ['relationship' => 0]), 3819, 'chk_children_relationship'],
            ['child_relationship_twelve', fn () => $child($a, 'Synthetic invalid relation', ['relationship' => 12]), 3819, 'chk_children_relationship'],
            ['child_status_two', fn () => $child($a, 'Synthetic invalid status', ['is_active' => 2]), 3819, 'chk_children_status'],
            ['child_status_null', fn () => $child($a, 'Synthetic null status', ['is_active' => null]), 1048, null],
            ['child_notes_2001', fn () => $child($a, 'Synthetic invalid notes', ['notes' => str_repeat('ع', 2001)]), 3819, 'chk_children_notes'],
            ['child_invalid_date', fn () => $child($a, 'Synthetic invalid date', ['birth_date' => '2023-02-29']), 1292, null],
            ['child_zero_date', fn () => $child($a, 'Synthetic invalid date', ['birth_date' => '0000-00-00']), 1292, null],
            ['child_zero_month', fn () => $child($a, 'Synthetic invalid date', ['birth_date' => '2023-00-01']), 1292, null],
        ];
        foreach ($cases as [$label, $operation, $code, $constraint]) {
            $this->assertRejected($operation, $code, $constraint, $label);
        }
        $this->assertTrue($fixtureSnapshot() == $fixtureBefore, 'Rejected writes changed persisted fixture rows.');
        $this->assertTrue($db->table('guardians')->where('id', $a)->update(['name' => 'Synthetic renamed guardian', 'phone' => '00000000001']) === 1
            && $db->table('children')->where('id', $c)->update(['gender' => 2, 'name' => 'Synthetic same name']) === 1, 'Same-record unique value update failed.');
    }

    public function test_migrated_collation_matches_measured_equality_and_like_matrix(): void
    {
        $db = DB::connection();
        $guardian = static fn (string $phone, array $fields = []): int => $db->table('guardians')->insertGetId(array_replace(['name' => 'Synthetic guardian', 'phone' => $phone], $fields));
        $child = static fn (int $guardianId, string $name, array $fields = []): int => $db->table('children')->insertGetId(array_replace(['guardian_id' => $guardianId, 'name' => $name, 'gender' => 1], $fields));
        $pairs = [
            ['identical', 'Synthetic Ahmed', 'Synthetic Ahmed', true, true],
            ['english-case', 'Synthetic Ahmed', 'Synthetic AHMED', true, true],
            ['english-accent', 'Synthetic Cafe', 'Synthetic Café', true, true],
            ['trailing-space', 'Synthetic Ahmed', 'Synthetic Ahmed ', true, false],
            ['leading-space', 'Synthetic Ahmed', ' Synthetic Ahmed', false, false],
            ['arabic-hamza', 'أحمد', 'احمد', false, false],
            ['arabic-alef-madda', 'آدم', 'ادم', false, false],
            ['arabic-diacritics', 'محمد', 'مُحَمَّد', true, false],
            ['arabic-ya', 'علي', 'على', false, false],
            ['arabic-ta-marbuta', 'هبة', 'هبه', false, false],
            ['arabic-tatweel', 'محمد', 'محـمد', false, false],
            ['arabic-different', 'مريم', 'سارة', false, false],
            ['unicode-canonical', 'Synthetic Café', "Synthetic Cafe\u{0301}", true, false],
            ['inner-space', 'Synthetic A B', 'Synthetic AB', false, false],
        ];
        foreach ($pairs as $i => [$label, $left, $right, $expected, $expectedLike]) {
            $g = $guardian(str_pad((string) ($i + 100), 11, '0', STR_PAD_LEFT));
            $first = $child($g, $left);
            $same = $db->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS equal_name, CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS like_name', [$left, $right, $left, $right]);
            $equal = (bool) $same->equal_name;
            $columnEqual = $db->table('children')->where('guardian_id', $g)->where('name', $right)->exists();
            $duplicate = false;
            try {
                $child($g, $right);
            } catch (QueryException $failure) {
                $this->assertTrue((int) ($failure->errorInfo[1] ?? 0) === 1062 && ($failure->errorInfo[0] ?? null) === '23000'
                    && str_contains((string) ($failure->errorInfo[2] ?? ''), 'uq_children_guardian_name'), 'Unexpected collation fixture rejection.');
                $duplicate = true;
            }
            $this->assertTrue($equal === $duplicate && $columnEqual === $equal && $expected === $equal && $expectedLike === (bool) $same->like_name, 'Candidate collation/index disagreement: '.$label.'.');
            $this->assertTrue($db->table('children')->where('id', $first)->value('name') === $left, 'Stored spelling changed.');
            }
    }

    private function assertRejected(Closure $operation, int|array $code, ?string $constraint, string $label): void
    {
        try {
            $operation();
        } catch (QueryException $failure) {
            $actual = (int) ($failure->errorInfo[1] ?? 0);
            $this->assertContains($actual, (array) $code, $label);
            if ($constraint !== null) {
                $this->assertTrue(str_contains((string) ($failure->errorInfo[2] ?? ''), $constraint), 'Unexpected rejected constraint: '.$label);
            }
            if (in_array($actual, [1062, 1451, 1452], true)) {
                $this->assertSame('23000', (string) ($failure->errorInfo[0] ?? ''), $label);
            }

            return;
        }

        $this->fail('MySQL accepted invalid synthetic fixture: '.$label);
    }
}
