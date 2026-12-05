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
            CREATE TABLE activity_groups (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             activity_id BIGINT UNSIGNED NOT NULL,
             name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci NOT NULL,
             capacity INT UNSIGNED NULL,
             start_date DATE NOT NULL,
             end_date DATE NULL,
             is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
             created_at TIMESTAMP NULL,
             updated_at TIMESTAMP NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_ag_activity_name (activity_id,name),
             KEY ix_ag_activity_active (activity_id,is_active),
             CONSTRAINT fk_ag_activity FOREIGN KEY (activity_id)
               REFERENCES activities(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_ag_name CHECK (CHAR_LENGTH(TRIM(name))>0),
             CONSTRAINT chk_ag_capacity CHECK (capacity IS NULL OR capacity>0),
             CONSTRAINT chk_ag_dates CHECK (end_date IS NULL OR end_date>=start_date),
             CONSTRAINT chk_ag_active CHECK (is_active IN (0,1))
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Activity Groups removal needs a separately reviewed data-preserving rollback.');
    }
};
