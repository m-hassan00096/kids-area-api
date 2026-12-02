<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Activity Groups schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        $server = $connection->selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset');
        if (preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) !== 1
            || version_compare($version[0], '8.0.16', '<')
            || $server->db !== $connection->getDatabaseName()
            || $server->engine !== 'InnoDB'
            || (! str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') && ! str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
            || ! str_contains($server->sql_mode, 'NO_ZERO_DATE')
            || ! str_contains($server->sql_mode, 'NO_ZERO_IN_DATE')
            || $server->utc_offset !== '00:00:00') {
            throw new RuntimeException('Activity Groups schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        // Exact preflight-verified DDL. One CREATE; no data or grant writes.
        $connection->statement(<<<'SQL'
            CREATE TABLE activity_group_schedules (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             group_id BIGINT UNSIGNED NOT NULL,
             slot_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
             day_of_week TINYINT UNSIGNED NOT NULL,
             start_time TIME NOT NULL,
             end_time TIME NOT NULL,
             effective_from DATE NOT NULL,
             effective_to DATE NULL,
             created_at TIMESTAMP NULL,
             updated_at TIMESTAMP NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_ags_version (group_id,slot_key,effective_from),
             UNIQUE KEY uq_ags_group_id_slot (group_id,id,slot_key),
             KEY ix_ags_group_day_period (group_id,day_of_week,effective_from),
             CONSTRAINT fk_ags_group FOREIGN KEY (group_id)
               REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_ags_day CHECK (day_of_week BETWEEN 0 AND 6),
             CONSTRAINT chk_ags_times CHECK (
               start_time>='00:00:00' AND end_time<'24:00:00'
               AND end_time>start_time
               AND SECOND(start_time)=0 AND SECOND(end_time)=0
             ),
             CONSTRAINT chk_ags_period CHECK (effective_to IS NULL OR effective_to>effective_from)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Activity Groups removal needs a separately reviewed data-preserving rollback.');
    }
};
