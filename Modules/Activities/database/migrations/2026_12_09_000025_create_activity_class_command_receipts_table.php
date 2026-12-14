<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Class Exceptions schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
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
            throw new RuntimeException('Class Exceptions schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        // One forward DDL statement; no data rewrite, grant or cleanup.
        $connection->statement(<<<'SQL'
            CREATE TABLE activity_class_command_receipts (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             actor_user_id BIGINT UNSIGNED NOT NULL,
             operation TINYINT UNSIGNED NOT NULL,
             context_id BIGINT UNSIGNED NOT NULL,
             key_hash BINARY(32) NOT NULL,
             request_hash BINARY(32) NOT NULL,
             target_is_exceptional TINYINT UNSIGNED NOT NULL,
             result_class_id BIGINT UNSIGNED NULL,
             occurred_at DATETIME(6) NOT NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_accr_scope (actor_user_id,operation,context_id,key_hash),
             CONSTRAINT chk_accr_scope CHECK (actor_user_id>0 AND context_id>0),
             CONSTRAINT chk_accr_operation CHECK (operation IN (1,2,3,4)),
             CONSTRAINT chk_accr_kind CHECK (target_is_exceptional IN (0,1)),
             CONSTRAINT chk_accr_result CHECK (
               (operation=1 AND target_is_exceptional=1
                AND result_class_id IS NOT NULL AND result_class_id>0)
               OR (operation IN (2,3,4) AND result_class_id IS NULL)
             )
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Class Exceptions removal needs a separately reviewed data-preserving rollback.');
    }
};
