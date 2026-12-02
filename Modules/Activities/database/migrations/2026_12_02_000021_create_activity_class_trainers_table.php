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
            CREATE TABLE activity_class_trainers (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             class_id BIGINT UNSIGNED NOT NULL,
             employee_id BIGINT UNSIGNED NOT NULL,
             created_at TIMESTAMP NULL,
             updated_at TIMESTAMP NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_act_class_employee (class_id,employee_id),
             KEY ix_act_employee_class (employee_id,class_id),
             CONSTRAINT fk_act_class FOREIGN KEY (class_id)
               REFERENCES activity_classes(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_act_employee FOREIGN KEY (employee_id)
               REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Activity Groups removal needs a separately reviewed data-preserving rollback.');
    }
};
