<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClassExceptionFixtureMigrations;

class ClassExceptionsForwardMigrationTest extends IdentityDatabaseTestCase
{
    protected function fixtureMigrationPaths(): array
    {
        return ClassExceptionFixtureMigrations::LEGACY;
    }

    public function test_populated_pre_f04_baseline_is_preserved_by_forward_only_migrations(): void
    {
        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertEqualsCanonicalizing(ClassExceptionFixtureMigrations::LEGACY_TABLES, DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA=DATABASE()')->pluck('TABLE_NAME')->all());

        $actor = DB::table('users')->insertGetId(['name' => 'Synthetic actor', 'username' => 'fixture.forward', 'password' => 'synthetic-not-a-login']);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic forward job']);
        $trainer = DB::table('employees')->insertGetId(['job_id' => $job, 'user_id' => $actor, 'name' => 'Synthetic trainer', 'attendance_type' => 2]);
        $activity = DB::table('activities')->insertGetId(['name' => 'Synthetic forward activity', 'supports_hourly' => 0, 'supports_subscription' => 1, 'monthly_price' => '100.00']);
        $group = DB::table('activity_groups')->insertGetId(['activity_id' => $activity, 'name' => 'Synthetic forward group', 'start_date' => '2027-01-03', 'end_date' => '2027-02-28']);
        $slot = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';
        $schedule = DB::table('activity_group_schedules')->insertGetId(['group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0, 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'effective_from' => '2027-01-03']);
        DB::table('activity_group_trainers')->insert(['group_id' => $group, 'employee_id' => $trainer, 'effective_from' => '2027-01-03']);
        $ordinary = ['group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => '2027-01-03', 'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-03 11:00:00'];
        $first = DB::table('activity_classes')->insertGetId($ordinary);
        $cancelled = DB::table('activity_classes')->insertGetId(array_replace($ordinary, ['occurrence_week' => '2027-01-10', 'starts_at' => '2027-01-10 10:00:00', 'ends_at' => '2027-01-10 11:00:00', 'status' => 2]));
        $exceptional = DB::table('activity_classes')->insertGetId(array_replace($ordinary, ['is_exceptional' => 1, 'schedule_id' => null, 'slot_key' => null, 'occurrence_week' => null, 'starts_at' => '2027-01-04 10:00:00', 'ends_at' => '2027-01-04 11:00:00']));
        foreach ([$first, $cancelled, $exceptional] as $id) {
            DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $trainer]);
        }

        $before = [];
        $schema = [];
        foreach (ClassExceptionFixtureMigrations::LEGACY_TABLES as $table) {
            $before[$table] = $this->rows($table);
            $schema[$table] = $this->ddl($table);
        }
        $oldClassColumns = $this->columns();
        $oldClassConstraints = $this->constraints();
        $oldClassIndexes = $this->indexes();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
        $this->assertSame(25, DB::table('migrations')->count());
        $this->assertSame(array_map(static fn (string $path): string => basename($path, '.php'), ClassExceptionFixtureMigrations::full()), DB::table('migrations')->orderBy('id')->pluck('migration')->all());
        foreach (ClassExceptionFixtureMigrations::LEGACY_TABLES as $table) {
            if ($table === 'activity_classes') {
                continue;
            }
            if ($table === 'migrations') {
                $oldRows = DB::table('migrations')->where('id', '<=', 21)->get()->map(static fn ($row): string => serialize((array) $row))->all();
                sort($oldRows, SORT_STRING);
                $this->assertSame($before[$table], $oldRows);
                $this->assertSame(preg_replace('/ AUTO_INCREMENT=\d+/', '', $schema[$table]), preg_replace('/ AUTO_INCREMENT=\d+/', '', $this->ddl($table)));

                continue;
            }
            $this->assertSame($before[$table], $this->rows($table), $table);
            $this->assertSame($schema[$table], $this->ddl($table), $table);
        }
        $this->assertSame($before['activity_classes'], $this->rows('activity_classes', true));
        $this->assertSame(3, DB::table('activity_classes')->where('revision', 1)->count());
        $this->assertSame($oldClassColumns, array_slice($this->columns(), 0, count($oldClassColumns)));
        $this->assertSame($oldClassIndexes, $this->indexes());
        $this->assertEqualsCanonicalizing([...$oldClassConstraints, 'chk_ac_revision:CHECK:YES'], $this->constraints());
        $this->assertEqualsCanonicalizing([...ClassExceptionFixtureMigrations::LEGACY_TABLES, ...ClassExceptionFixtureMigrations::EXCEPTION_TABLES], DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA=DATABASE()')->pluck('TABLE_NAME')->all());
        foreach (ClassExceptionFixtureMigrations::EXCEPTION_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        $after = $this->rows('migrations');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
        $this->assertSame($after, $this->rows('migrations'));
        $this->assertSame($before['activity_classes'], $this->rows('activity_classes', true));
        fwrite(STDOUT, 'F04_FORWARD_MIGRATION '.json_encode(['mysql' => DB::selectOne('SELECT VERSION() AS version')->version, 'beforeMigrations' => 21, 'afterMigrations' => 25, 'oldTablesPreserved' => count(ClassExceptionFixtureMigrations::LEGACY_TABLES), 'classes' => 3, 'newTablesEmpty' => true, 'revisionDefaultOne' => true, 'repeatNoOp' => true], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    private function rows(string $table, bool $excludeRevision = false): array
    {
        $rows = DB::table($table)->get()->map(static function ($row) use ($excludeRevision): string {
            $values = (array) $row;
            if ($excludeRevision) {
                unset($values['revision']);
            }

            return serialize($values);
        })->all();
        sort($rows, SORT_STRING);

        return $rows;
    }

    private function ddl(string $table): string
    {
        return (string) array_values((array) DB::selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96)))[1];
    }

    private function columns(): array
    {
        return array_map(static fn ($row): array => (array) $row, DB::select("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,COLLATION_NAME,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='activity_classes' ORDER BY ORDINAL_POSITION"));
    }

    private function constraints(): array
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA=DATABASE()')->where('TABLE_NAME', 'activity_classes')->orderBy('CONSTRAINT_NAME')->selectRaw("CONCAT(CONSTRAINT_NAME,':',CONSTRAINT_TYPE,':',ENFORCED) AS signature")->pluck('signature')->all();
    }

    private function indexes(): array
    {
        return array_map(static fn ($row): array => (array) $row, DB::select("SELECT INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SEQ_IN_INDEX,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='activity_classes' ORDER BY INDEX_NAME,SEQ_IN_INDEX"));
    }
}
