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
            CREATE TABLE activity_classes (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             group_id BIGINT UNSIGNED NOT NULL,
             schedule_id BIGINT UNSIGNED NULL,
             slot_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
             occurrence_week DATE NULL,
             starts_at DATETIME NOT NULL,
             ends_at DATETIME NOT NULL,
             status TINYINT UNSIGNED NOT NULL DEFAULT 0,
             is_exceptional TINYINT UNSIGNED NOT NULL DEFAULT 0,
             created_at TIMESTAMP NULL,
             updated_at TIMESTAMP NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_ac_occurrence (group_id,slot_key,occurrence_week),
             KEY ix_ac_schedule (group_id,schedule_id,slot_key),
             KEY ix_ac_group_start (group_id,starts_at),
             KEY ix_ac_start_status (starts_at,status),
             CONSTRAINT fk_ac_group FOREIGN KEY (group_id)
               REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_ac_schedule FOREIGN KEY (group_id,schedule_id,slot_key)
               REFERENCES activity_group_schedules(group_id,id,slot_key)
               ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_ac_status CHECK (status IN (0,1,2)),
             CONSTRAINT chk_ac_time CHECK (ends_at>starts_at),
             CONSTRAINT chk_ac_identity CHECK (
               (is_exceptional=0 AND schedule_id IS NOT NULL AND slot_key IS NOT NULL
                AND occurrence_week IS NOT NULL)
               OR (is_exceptional=1 AND schedule_id IS NULL AND slot_key IS NULL
                AND occurrence_week IS NULL)
             ),
             CONSTRAINT chk_ac_week CHECK (occurrence_week IS NULL OR DAYOFWEEK(occurrence_week)=1)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Activity Groups removal needs a separately reviewed data-preserving rollback.');
    }
};
