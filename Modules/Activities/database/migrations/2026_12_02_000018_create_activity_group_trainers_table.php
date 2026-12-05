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
            CREATE TABLE activity_group_trainers (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             group_id BIGINT UNSIGNED NOT NULL,
             employee_id BIGINT UNSIGNED NOT NULL,
             effective_from DATE NOT NULL,
             effective_to DATE NULL,
             created_at TIMESTAMP NULL,
             updated_at TIMESTAMP NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_agt_version (group_id,employee_id,effective_from),
             KEY ix_agt_group_period (group_id,effective_from,effective_to),
             KEY ix_agt_employee_period (employee_id,effective_from,effective_to),
             CONSTRAINT fk_agt_group FOREIGN KEY (group_id)
               REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_agt_employee FOREIGN KEY (employee_id)
               REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_agt_period CHECK (effective_to IS NULL OR effective_to>effective_from)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Activity Groups removal needs a separately reviewed data-preserving rollback.');
    }
};
